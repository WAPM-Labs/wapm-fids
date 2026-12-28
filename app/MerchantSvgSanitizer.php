<?php
declare(strict_types=1);
namespace Wapm;

use DOMDocument;
use DOMElement;
use DOMNode;
use InvalidArgumentException;
require_once __DIR__.'/MediaValidationException.php';

/** Rebuild a small, self-contained drawing. Uploaded XML is never stored verbatim. */
final class MerchantSvgSanitizer {
    public const BUILD='runtime2';
    public const MAX_BYTES=524288;
    public const MAX_NODES=5000;
    private const NS='http://www.w3.org/2000/svg';
    private const XLINK='http://www.w3.org/1999/xlink';
    private const ELEMENTS=['svg','g','path','rect','circle','ellipse','line','polyline','polygon','defs','linearGradient','radialGradient','stop','clipPath','mask','title','desc'];
    private const PRESENTATION=['fill','stroke','stroke-width','stroke-linecap','stroke-linejoin','stroke-miterlimit','stroke-dasharray','stroke-dashoffset','fill-rule','clip-rule','opacity','fill-opacity','stroke-opacity','transform','clip-path','mask','stop-color','stop-opacity','color','visibility','display'];
    private const COMMON=['id',...self::PRESENTATION];
    private const SPECIFIC=[
        'svg'=>['viewBox','width','height','preserveAspectRatio'], 'g'=>[], 'defs'=>[],
        'use'=>['href','x','y','width','height'],
        'path'=>['d'], 'rect'=>['x','y','width','height','rx','ry'], 'circle'=>['cx','cy','r'],
        'ellipse'=>['cx','cy','rx','ry'], 'line'=>['x1','y1','x2','y2'], 'polyline'=>['points'], 'polygon'=>['points'],
        'linearGradient'=>['x1','y1','x2','y2','gradientUnits','gradientTransform','spreadMethod','href'],
        'radialGradient'=>['cx','cy','r','fx','fy','fr','gradientUnits','gradientTransform','spreadMethod','href'],
        'stop'=>['offset','stop-color','stop-opacity'], 'clipPath'=>['clipPathUnits'],
        'mask'=>['x','y','width','height','maskUnits','maskContentUnits'], 'title'=>[], 'desc'=>[],
    ];
    private int $nodes=0;
    private int $drawingChars=0;
    private array $ids=[];
    private array $idElements=[];
    private array $references=[];
    private array $containment=[];
    private array $sourceIds=[];
    private array $rules=[];
    private int $cssChars=0;
    private array $inline=[];
    private bool $normalized=false;
    private string $stage='xml_parse';
    private function fail(string $key='merchant.svg_unsafe'): never { throw new MediaValidationException($key,$this->stage); }
    private function at(string $stage,callable $action): mixed {
        $previous=$this->stage;$this->stage=$this->normalized?'normalized_scan':$stage;
        try{return $action();}finally{$this->stage=$previous;}
    }
    public static function sanitize(string $xml): string {
        if(!class_exists(DOMDocument::class) || !function_exists('libxml_use_internal_errors')) throw new MediaValidationException('merchant.svg_unavailable','runtime_validation');
        return (new self())->clean($xml);
    }
    private function clean(string $xml,bool $normalized=false): string {
        $this->normalized=$normalized;
        $this->stage=$normalized?'normalized_reparse':'xml_parse';
        if(strlen($xml)>self::MAX_BYTES) $this->fail('merchant.svg_size');
        if(str_starts_with($xml,"\xEF\xBB\xBF")) $xml=substr($xml,3);
        if($xml==='' || str_contains($xml,"\0") || !preg_match('//u',$xml)) $this->fail('merchant.svg_malformed');
        if(preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i',$xml)) $this->fail('merchant.svg_unsafe_xml');
        $previous=libxml_use_internal_errors(true);
        try {
            $input=new DOMDocument();
            $input->resolveExternals=false; $input->substituteEntities=false; $input->validateOnParse=false;
            if(!$input->loadXML($xml,LIBXML_NONET|LIBXML_NOBLANKS|LIBXML_COMPACT)) $this->fail('merchant.svg_malformed');
            if($input->doctype) $this->fail('merchant.svg_unsafe_xml');
            $this->stage=$normalized?'normalized_scan':'root_validation';
            if(!$input->documentElement || $input->documentElement->localName!=='svg' || $input->documentElement->namespaceURI!==self::NS) $this->fail('merchant.svg_invalid');
            foreach($input->childNodes as $node) if($node->nodeType===XML_PI_NODE || $node->nodeType===XML_DOCUMENT_TYPE_NODE) $this->fail('merchant.svg_unsafe_script');
            // Inspect every raw node, even metadata that will be discarded. No active content hides there.
            $this->stage=$normalized?'normalized_scan':'raw_scan';
            $this->scan($input->documentElement,0);
            $this->nodes=0;
            $output=new DOMDocument('1.0','UTF-8');
            $this->stage=$normalized?'normalized_scan':'copy_tree';
            $root=$this->copy($input->documentElement,$output,0);
            $output->appendChild($root);
            $this->stage=$normalized?'normalized_scan':'dimensions';
            $this->dimensions($root);
            $this->stage=$normalized?'normalized_scan':'reference_validation';
            foreach($this->references as [$from,$target,$types]) {
                if(!isset($this->ids[$target]) || !in_array($this->ids[$target],$types,true)) $this->fail('merchant.svg_reference_invalid');
            }
            // Internal gradient/mask references must also be acyclic and bounded.
            $edges=$this->containment;
            foreach($this->references as [$from,$target]) if($from!=='') $edges[$from][]=$target;
            $states=[]; $heights=[];
            foreach(array_keys($edges) as $id) $this->visit($id,$edges,$states,$heights);
            $costs=[];$this->expandedCost($root,$costs);
            $safe=$output->saveXML($root);
            if(!is_string($safe) || strlen($safe)>self::MAX_BYTES) $this->fail('merchant.svg_size');
            // Reparse and validate the serialized result in strict normalized mode.
            if(!$normalized) (new self())->clean($safe,true);
            return $safe;
        } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
    }
    private function validId(string $id): bool { return (bool)preg_match('/^[A-Za-z_][A-Za-z0-9_.:-]{0,127}$/D',$id); }

    private function scan(DOMNode $node,int $depth,bool $discarded=false): void {
        if(++$this->nodes>self::MAX_NODES || $depth>32) $this->fail('merchant.svg_complex');
        if($node->nodeType===XML_PI_NODE) $this->fail('merchant.svg_unsafe_script');
        if($node->nodeType===XML_ENTITY_REF_NODE || $node->nodeType===XML_DOCUMENT_TYPE_NODE) $this->fail('merchant.svg_unsafe_xml');
        if($node instanceof DOMElement) {
            $tag=$node->localName;
            if(in_array(strtolower($tag),['script','foreignobject','iframe','object','embed','audio','video','canvas','link','meta','animate','animatemotion','animatetransform','set'],true)) $this->fail('merchant.svg_unsafe_script');
            foreach($node->attributes as $attr) {
                $name=$attr->localName;$value=trim($attr->value);
                if($attr->namespaceURI==='http://www.w3.org/2000/xmlns/') continue;
                if(preg_match('/^on/i',$name)) $this->fail('merchant.svg_unsafe_event');
                if(strlen($value)>32768 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value)) $this->fail('merchant.svg_invalid');
                if(in_array(strtolower($name),['href','src','base'],true) && !preg_match('/^#[A-Za-z_][A-Za-z0-9_.:-]{0,127}$/D',$value)) $this->fail('merchant.svg_external_resource');
                if($name==='style' || in_array($name,self::PRESENTATION,true)) {
                    $uriCheck=preg_replace('/url\(#[A-Za-z_][A-Za-z0-9_.:-]{0,127}\)/','',$value);
                    if(preg_match('~(?:javascript|vbscript|data|file|ftp|https?):|//~i',$uriCheck)) $this->fail('merchant.svg_external_resource');
                }
                if($name==='id') {
                    if(!$this->validId($value) || isset($this->sourceIds[$value])) $this->fail('merchant.svg_reference_invalid');
                    $this->sourceIds[$value]=true;
                }
                if(!$attr->namespaceURI && $name==='class' && (!preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,127}(?:\s+[A-Za-z_][A-Za-z0-9_-]{0,127}){0,31}$/D',$value) || $this->normalized)) $this->fail('merchant.svg_unsafe_css');
                if(!$attr->namespaceURI && $name==='style') {
                    if($this->normalized) $this->fail('merchant.svg_unsafe_css');
                    $this->accountCss($value);
                    $this->inline[$node->getNodePath()]=$this->at('css_declaration',fn()=>$this->declarations($value));
                }
                if($node===($node->ownerDocument->documentElement) && in_array($name,['x','y'],true)) $this->numbers($this->length($name,$value));
            }
            $discarded=$discarded || $node->namespaceURI!==self::NS || in_array($tag,['metadata','namedview'],true);
            if($tag==='style' && $node->namespaceURI===self::NS) {
                if($this->normalized) $this->fail('merchant.svg_unsafe_css');
                if($node->hasAttribute('type') && strtolower(trim($node->getAttribute('type')))!=='text/css') $this->fail('merchant.svg_unsafe_css');
                if($node->hasAttribute('media') || $node->hasAttribute('scoped')) $this->fail('merchant.svg_unsafe_css');
                foreach($node->childNodes as $child) if($child instanceof DOMElement) $this->fail('merchant.svg_unsafe_css');
                $this->accountCss($node->textContent);$this->at('css_parse',fn()=>$this->stylesheet($node->textContent,!$discarded));
            }
            if($tag==='image') $this->fail('merchant.svg_unsupported');
        }
        foreach($node->childNodes as $child) $this->scan($child,$depth+1,$discarded);
    }

    private function cssText(string $text): string {
        $text=preg_replace('~/\*.*?\*/~s','',$text);
        // No CSS escapes/at-rules/functions with browser-specific or dynamic interpretation.
        if(str_contains($text,'/*') || str_contains($text,'*/') || str_contains($text,'\\') || str_contains($text,'@') || preg_match('/(?:expression|var|attr)\s*\(|(?:behavior|-moz-binding)\s*:/i',$text)) $this->fail('merchant.svg_unsafe_css');
        $uriCheck=preg_replace('/url\(#[A-Za-z_][A-Za-z0-9_.:-]{0,127}\)/','',$text);
        if(preg_match('~(?:javascript|vbscript|data|file|ftp|https?):|//~i',$uriCheck)) $this->fail('merchant.svg_external_resource');
        return trim($text);
    }
    private function accountCss(string $text): void {
        $this->cssChars+=strlen($text);if($this->cssChars>65536) $this->fail('merchant.svg_complex');
    }

    /** The only dropped CSS properties are documented, inert Illustrator export hints. */
    private function declarations(string $text): array {
        $text=$this->cssText($text);$result=[];
        if(strpbrk($text,'{}')!==false) $this->fail('merchant.svg_unsafe_css');
        foreach(explode(';',$text) as $entry) {
            if(trim($entry)==='') continue;
            if(!preg_match('/^\s*([a-zA-Z-]+)\s*:\s*(.+?)\s*$/Ds',$entry,$match)) $this->fail('merchant.svg_unsafe_css');
            $property=strtolower($match[1]);$value=trim($match[2]);$important=false;
            if(preg_match('/\s*!important$/i',$value)) { $important=true;$value=trim(preg_replace('/\s*!important$/i','',$value)); }
            if($value==='' || strlen($value)>2048 || str_contains($value,'!')) $this->fail('merchant.svg_unsafe_css');
            if(in_array($property,['enable-background','overflow'],true)) {
                if(preg_match('/url\s*\(/i',$value)) $this->fail('merchant.svg_unsafe_css');
                continue;
            }
            if(!in_array($property,self::PRESENTATION,true)) $this->fail('merchant.svg_unsafe_css');
            $value=$this->length($property,$value);
            // Value validators also reject external, malformed and wrongly typed url() references.
            $this->attribute($property,$value,'','g');
            if(!isset($result[$property]) || $important || !$result[$property]['important']) $result[$property]=['value'=>$value,'important'=>$important];
        }
        return $result;
    }

    private function stylesheet(string $text,bool $apply=true): void {
        $text=$this->cssText($text);$offset=0;$length=strlen($text);
        while($offset<$length) {
            if(!preg_match('/\G\s*([^{}]+)\{([^{}]*)\}\s*/s',$text,$match,0,$offset)) $this->fail('merchant.svg_unsafe_css');
            $declarations=$this->at('css_declaration',fn()=>$this->declarations($match[2]));
            $selectors=explode(',',trim($match[1]));
            if(count($selectors)>16) $this->fail('merchant.svg_complex');
            foreach($selectors as $selector) {
                $selector=trim($selector);
                if(preg_match('/^\.([A-Za-z_][A-Za-z0-9_-]{0,127})$/D',$selector,$parts)) $rule=['kind'=>'class','value'=>$parts[1],'specificity'=>10];
                elseif(preg_match('/^#([A-Za-z_][A-Za-z0-9_-]{0,127})$/D',$selector,$parts)) $rule=['kind'=>'id','value'=>$parts[1],'specificity'=>100];
                elseif(preg_match('/^([A-Za-z]+)\.([A-Za-z_][A-Za-z0-9_-]{0,127})$/D',$selector,$parts) && in_array($parts[1],[...self::ELEMENTS,'use'],true)) $rule=['kind'=>'tagclass','tag'=>$parts[1],'value'=>$parts[2],'specificity'=>11];
                else $this->fail('merchant.svg_unsafe_css');
                if(count($this->rules)>=512) $this->fail('merchant.svg_complex');
                if($apply) $this->rules[]=$rule+['declarations'=>$declarations,'order'=>count($this->rules)];
            }
            $offset+=strlen($match[0]);
        }
    }

    private function cascade(DOMElement $node,array $attributes): array {
        $chosen=[];
        foreach($attributes as $name=>$value) $chosen[$name]=['value'=>$value,'priority'=>[0,0,-1]];
        $classes=preg_split('/\s+/',trim($node->getAttribute('class')));
        foreach($this->rules as $rule) {
            $matches=$rule['kind']==='id'?$node->getAttribute('id')===$rule['value']:in_array($rule['value'],$classes,true) && ($rule['kind']!=='tagclass' || $node->localName===$rule['tag']);
            if(!$matches) continue;
            foreach($rule['declarations'] as $name=>$entry) {
                $priority=[(int)$entry['important'],$rule['specificity'],$rule['order']];
                if(!isset($chosen[$name]) || $priority>=$chosen[$name]['priority']) $chosen[$name]=['value'=>$entry['value'],'priority'=>$priority];
            }
        }
        foreach($this->inline[$node->getNodePath()]??[] as $name=>$entry) {
            $priority=[(int)$entry['important'],1000,PHP_INT_MAX];
            if(!isset($chosen[$name]) || $priority>=$chosen[$name]['priority']) $chosen[$name]=['value'=>$entry['value'],'priority'=>$priority];
        }
        return array_map(static fn($entry)=>$entry['value'],$chosen);
    }

    private function length(string $name,string $value): string {
        if(in_array($name,['x','y','width','height','rx','ry','cx','cy','r','fx','fy','fr','x1','x2','y1','y2','stroke-width','stroke-dashoffset','stroke-dasharray'],true))
            $value=preg_replace('/(?<=[0-9])px\b/i','',$value);
        return $value;
    }

    private function copy(DOMElement $node,DOMDocument $output,int $depth,string $parentId=''): DOMElement {
        if(++$this->nodes>self::MAX_NODES || $depth>32) $this->fail('merchant.svg_complex');
        $tag=$node->localName;
        if(!in_array($tag,[...self::ELEMENTS,'use'],true) || $node->namespaceURI!==self::NS || ($tag==='svg' && $depth!==0)) $this->fail('merchant.svg_unsupported');
        $clean=$output->createElementNS(self::NS,$tag);
        $id=$node->getAttribute('id');
        if($id!=='' && (!$this->validId($id) || isset($this->ids[$id]))) $this->fail('merchant.svg_reference_invalid');
        if($id!=='') { $this->ids[$id]=$tag;$this->idElements[$id]=$clean; }
        if($id!=='' && $parentId!=='') $this->containment[$parentId][]=$id;
        $owner=$id!==''?$id:$parentId;
        $presentation=[];
        foreach($node->attributes as $attribute) {
            $name=$attribute->localName; $namespace=$attribute->namespaceURI;
            if($namespace==='http://www.w3.org/2000/xmlns/') {
                continue;
            }
            if($namespace==='http://www.w3.org/XML/1998/namespace' && $name==='space') {
                if(!in_array($attribute->value,['preserve','default'],true)) $this->fail('merchant.svg_invalid');
                continue;
            }
            if($namespace && !($namespace===self::XLINK && $name==='href')) continue;
            if(in_array($name,['class','style','version','enable-background'],true) || ($tag==='svg' && in_array($name,['x','y'],true))) continue;
            // Harmless export metadata is omitted, never copied as an unrestricted attribute.
            if(!in_array($name,array_merge(self::COMMON,self::SPECIFIC[$tag]),true)) continue;
            $value=trim($attribute->value);
            if(strlen($value)>32768 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value)) $this->fail();
            if(in_array($name,self::PRESENTATION,true)) { $presentation[$name]=$value;continue; }
            $value=$this->length($name,$value);
            $this->attribute($name,$value,$owner,$tag);
            if($clean->hasAttribute($name) && $clean->getAttribute($name)!==$value) $this->fail('merchant.svg_reference_invalid');
            $clean->setAttribute($name,$value);
        }
        foreach($this->cascade($node,$presentation) as $name=>$value) {
            $value=$this->length($name,$value);$this->attribute($name,$value,$owner,$tag);$clean->setAttribute($name,$value);
        }
        if($tag==='use' && !$clean->hasAttribute('href')) $this->fail('merchant.svg_reference_invalid');
        foreach($node->childNodes as $child) {
            if($child instanceof DOMElement) {
                if(in_array($tag,['title','desc'],true)) $this->fail();
                if($child->namespaceURI!==self::NS || in_array($child->localName,['style','metadata','namedview'],true)) continue;
                $clean->appendChild($this->copy($child,$output,$depth+1,$owner));
            } elseif(in_array($child->nodeType,[XML_TEXT_NODE,XML_CDATA_SECTION_NODE],true)) {
                if(++$this->nodes>self::MAX_NODES) $this->fail('merchant.svg_complex');
                if(trim($child->textContent)==='') continue;
                if(!in_array($tag,['title','desc'],true) || strlen($child->textContent)>1024) $this->fail();
                $clean->appendChild($output->createTextNode($child->textContent));
            } elseif($child->nodeType!==XML_COMMENT_NODE) $this->fail();
            else if(++$this->nodes>self::MAX_NODES) $this->fail('merchant.svg_complex');
        }
        return $clean;
    }
    private function numbers(string $value,int $min=1,int $max=1,bool $percent=false): array {
        $number='[-+]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][-+]?\d{1,3})?';
        if(!preg_match('/^'.$number.($percent?'%?':'').'(?:[\s,]+'.$number.($percent?'%?':'').')*$/D',$value)) $this->fail('merchant.svg_invalid');
        $parts=preg_split('/[\s,]+/',$value);
        if(count($parts)<$min || count($parts)>$max) $this->fail('merchant.svg_invalid');
        $values=[];
        foreach($parts as $part) { $n=(float)rtrim($part,'%'); if(!is_finite($n) || abs($n)>4096) $this->fail('merchant.svg_invalid'); $values[]=$n; }
        return $values;
    }
    private function reference(string $value,string $from,array $types,bool $url=true): void {
        $pattern=$url?'/^url\(#([A-Za-z_][A-Za-z0-9_.:-]{0,127})\)$/D':'/^#([A-Za-z_][A-Za-z0-9_.:-]{0,127})$/D';
        if(!preg_match($pattern,$value,$match)) $this->fail('merchant.svg_reference_invalid');
        $this->references[]=[$from,$match[1],$types];
    }
    private function paint(string $value,string $from,bool $urls=true): void {
        if(str_starts_with($value,'url(')) { if(!$urls) $this->fail('merchant.svg_invalid');$this->reference($value,$from,['linearGradient','radialGradient']); return; }
        if(preg_match('/^#(?:[a-fA-F0-9]{3}|[a-fA-F0-9]{4}|[a-fA-F0-9]{6}|[a-fA-F0-9]{8})$/D',$value)) return;
        $colors='none currentcolor inherit transparent aliceblue antiquewhite aqua aquamarine azure beige bisque black blanchedalmond blue blueviolet brown burlywood cadetblue chartreuse chocolate coral cornflowerblue cornsilk crimson cyan darkblue darkcyan darkgoldenrod darkgray darkgrey darkgreen darkkhaki darkmagenta darkolivegreen darkorange darkorchid darkred darksalmon darkseagreen darkslateblue darkslategray darkslategrey darkturquoise darkviolet deeppink deepskyblue dimgray dimgrey dodgerblue firebrick floralwhite forestgreen fuchsia gainsboro ghostwhite gold goldenrod gray grey green greenyellow honeydew hotpink indianred indigo ivory khaki lavender lavenderblush lawngreen lemonchiffon lightblue lightcoral lightcyan lightgoldenrodyellow lightgray lightgrey lightgreen lightpink lightsalmon lightseagreen lightskyblue lightslategray lightslategrey lightsteelblue lightyellow lime limegreen linen magenta maroon mediumaquamarine mediumblue mediumorchid mediumpurple mediumseagreen mediumslateblue mediumspringgreen mediumturquoise mediumvioletred midnightblue mintcream mistyrose moccasin navajowhite navy oldlace olive olivedrab orange orangered orchid palegoldenrod palegreen paleturquoise palevioletred papayawhip peachpuff peru pink plum powderblue purple rebeccapurple red rosybrown royalblue saddlebrown salmon sandybrown seagreen seashell sienna silver skyblue slateblue slategray slategrey snow springgreen steelblue tan teal thistle tomato turquoise violet wheat white whitesmoke yellow yellowgreen';
        if(in_array(strtolower($value),explode(' ',$colors),true)) return;
        if(preg_match('/^(rgb|rgba)\(([^()]*)\)$/D',$value,$match)) {
            $count=$match[1]==='rgb'?3:4;$parts=preg_split('/[\s,]+/',trim($match[2]));$values=$this->numbers(trim($match[2]),$count,$count,true);
            foreach($values as $i=>$number) if($number<0 || $number>(str_ends_with($parts[$i],'%')?100:($i===3?1:255))) $this->fail('merchant.svg_invalid');
            return;
        }
        $this->fail('merchant.svg_invalid');
    }
    private function attribute(string $name,string $value,string $id,string $tag): void {
        if($name==='id') return;
        if($name==='href') { $this->reference($value,$id,$tag==='use'?['g','path','rect','circle','ellipse','line','polyline','polygon','use']:['linearGradient','radialGradient'],false); return; }
        if(in_array($name,['fill','stroke','stop-color','color'],true)) { $this->paint($value,$id,in_array($name,['fill','stroke'],true)); return; }
        if(in_array($name,['mask','clip-path'],true)) { if($value!=='none') $this->reference($value,$id,[$name==='mask'?'mask':'clipPath']); return; }
        if($name==='d') {
            if($value==='' || strlen($value)>16384 || preg_match('/[^MmZzLlHhVvCcSsQqTtAa0-9eE+.,\s-]/',$value) || preg_match_all('/[MmZzLlHhVvCcSsQqTtAa]/',$value)>2048) $this->fail('merchant.svg_complex');
            preg_match_all('/[-+]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][-+]?\d+)?/',$value,$parts);
            if(count($parts[0])>8192) $this->fail('merchant.svg_complex');
            foreach($parts[0] as $part) if(!is_finite((float)$part) || abs((float)$part)>4096) $this->fail('merchant.svg_invalid');
            $this->drawingChars+=strlen($value); if($this->drawingChars>131072) $this->fail('merchant.svg_complex'); return;
        }
        if($name==='points') { $values=$this->numbers($value,4,8192); if(count($values)%2!==0) $this->fail('merchant.svg_invalid'); $this->drawingChars+=strlen($value); if($this->drawingChars>131072) $this->fail('merchant.svg_complex'); return; }
        if(in_array($name,['transform','gradientTransform'],true)) {
            $rest=$value; $count=0;
            while($rest!=='') {
                if(++$count>16 || !preg_match('/^(matrix|translate|scale|rotate|skewX|skewY)\(([^()]*)\)[\s,]*/',$rest,$match)) $this->fail('merchant.svg_invalid');
                $values=$this->numbers(trim($match[2]),1,6); $arity=count($values);
                if(!in_array($arity,match($match[1]) {'matrix'=>[6],'translate','scale'=>[1,2],'rotate'=>[1,3],default=>[1]},true)) $this->fail('merchant.svg_invalid');
                if(in_array($match[1],['scale','matrix'],true) && max(array_map('abs',array_slice($values,0,$match[1]==='matrix'?4:2)))>100) $this->fail('merchant.svg_invalid');
                $rest=substr($rest,strlen($match[0]));
            }
            return;
        }
        $enums=['visibility'=>['visible','hidden','collapse'],'display'=>['inline','block','inline-block','none'],'fill-rule'=>['nonzero','evenodd'],'clip-rule'=>['nonzero','evenodd'],'stroke-linecap'=>['butt','round','square'],'stroke-linejoin'=>['miter','round','bevel'],'gradientUnits'=>['userSpaceOnUse','objectBoundingBox'],'clipPathUnits'=>['userSpaceOnUse','objectBoundingBox'],'maskUnits'=>['userSpaceOnUse','objectBoundingBox'],'maskContentUnits'=>['userSpaceOnUse','objectBoundingBox'],'spreadMethod'=>['pad','reflect','repeat']];
        if(isset($enums[$name])) { if(!in_array($value,$enums[$name],true)) $this->fail('merchant.svg_invalid'); return; }
        if($name==='preserveAspectRatio') { if(!preg_match('/^(?:none|x(?:Min|Mid|Max)Y(?:Min|Mid|Max)(?: (?:meet|slice))?)$/D',$value)) $this->fail('merchant.svg_invalid'); return; }
        if($name==='viewBox') { try{$this->numbers($value,4,4);}catch(InvalidArgumentException){$this->fail('merchant.svg_dimensions_invalid');} return; }
        if($name==='stroke-dasharray' && $value==='none') return;
        if($tag==='svg' && in_array($name,['width','height'],true)) $value=preg_replace('/px$/','',$value);
        try{$numbers=$this->numbers($value,1,$name==='stroke-dasharray'?64:1,$tag!=='svg');}
        catch(InvalidArgumentException $e){if($tag==='svg' && in_array($name,['width','height'],true))$this->fail('merchant.svg_dimensions_invalid');throw $e;}
        if($tag==='mask' && str_ends_with($value,'%') && abs($numbers[0])>200) $this->fail('merchant.svg_invalid');
        if(in_array($name,['opacity','fill-opacity','stroke-opacity','stop-opacity','offset'],true)) { if($numbers[0]<0 || $numbers[0]>(str_ends_with($value,'%')?100:1)) $this->fail('merchant.svg_invalid'); }
        if(in_array($name,['width','height','r','rx','ry','fr','stroke-width','stroke-miterlimit','stroke-dasharray'],true) && min($numbers)<0) $this->fail('merchant.svg_invalid');
    }
    private function dimensions(DOMElement $root): void {
        if($root->hasAttribute('viewBox')) { $values=$this->numbers($root->getAttribute('viewBox'),4,4); $width=$values[2]; $height=$values[3]; }
        elseif($root->hasAttribute('width') && $root->hasAttribute('height')) { $width=$this->numbers(preg_replace('/px$/','',$root->getAttribute('width')))[0]; $height=$this->numbers(preg_replace('/px$/','',$root->getAttribute('height')))[0]; }
        else $this->fail('merchant.svg_dimensions_invalid');
        if($width<=0 || $height<=0 || max($width,$height)>4096 || $width*$height>16000000) $this->fail('merchant.svg_dimensions_invalid');
        foreach(['width','height'] as $name) if($root->hasAttribute($name)) { $value=$this->numbers(preg_replace('/px$/','',$root->getAttribute($name)))[0]; if($value<=0 || $value>4096) $this->fail('merchant.svg_dimensions_invalid'); }
    }
    /** Bound the effective drawing too: small nested use graphs must not expand exponentially. */
    private function expandedCost(DOMElement $node,array &$memo,int $references=0): int {
        if($references>16) $this->fail('merchant.svg_complex');
        $key=$node->getNodePath();if(isset($memo[$key]))return $memo[$key];
        $cost=1;
        if($node->localName==='use') $cost+=$this->expandedCost($this->idElements[substr($node->getAttribute('href'),1)],$memo,$references+1);
        foreach($node->childNodes as $child) if($child instanceof DOMElement) {
            $cost+=$this->expandedCost($child,$memo,$references);
            if($cost>self::MAX_NODES) $this->fail('merchant.svg_complex');
        }
        if($cost>self::MAX_NODES) $this->fail('merchant.svg_complex');
        return $memo[$key]=$cost;
    }
    private function visit(string $id,array $edges,array &$states,array &$heights,int $depth=0): int {
        if($depth>16) $this->fail('merchant.svg_complex');
        if(($states[$id]??0)===1) $this->fail('merchant.svg_reference_cycle');
        if(($states[$id]??0)===2) return $heights[$id];
        $states[$id]=1; $height=0;
        foreach($edges[$id]??[] as $target) $height=max($height,1+$this->visit($target,$edges,$states,$heights,$depth+1));
        if($height>16) $this->fail('merchant.svg_complex');
        $states[$id]=2; return $heights[$id]=$height;
    }
}
