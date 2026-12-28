<?php
declare(strict_types=1);
namespace Wapm;

/** FIDS media stays within the private application; uploaded originals are never served. */
final class FidsMedia {
    private const LOGO_MAX=524288;
    private const POSTER_MAX=4194304;
    private const POSTER_OUTPUT=524288;

    public static function upload(string $field,bool $poster=false): ?string {
        $f=$_FILES[$field]??null;
        if ($f===null || ($f['error']??null)===UPLOAD_ERR_NO_FILE) return null;
        $error=$poster?'poster_image':'logo_image';
        $limit=$poster?self::POSTER_MAX:self::LOGO_MAX;
        if (!$poster && is_array($f)) {
            if (in_array($f['error']??null,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true) || ($f['size']??0)>$limit)
                Fids::fail('logo_too_large');
            if (($f['error']??null)!==UPLOAD_ERR_OK) Fids::fail('logo_upload_failed');
        }
        if (!is_array($f)||($f['error']??null)!==UPLOAD_ERR_OK||!is_int($f['size']??null)
            ||$f['size']<=0||$f['size']>$limit||!is_string($f['tmp_name']??null)
            ||!is_uploaded_file($f['tmp_name'])) Fids::fail($error);
        $bytes=file_get_contents($f['tmp_name'],false,null,0,$limit+1);
        if (!is_string($bytes)||strlen($bytes)!==$f['size']||strlen($bytes)>$limit) Fids::fail($error);
        return $poster?self::poster($bytes):self::logo($bytes);
    }

    public const SERVICE_LOGO_LIMIT=6;
    public static function serviceLogoId(mixed $id,array $logos): string {
        return is_string($id)&&preg_match('/^s-[a-f0-9]{20}$/D',$id)&&isset($logos[$id])
            &&is_array($logos[$id])&&self::isLogo((string)($logos[$id]['logo']??''))?$id:'';
    }

    /** Only trusted uploads, never accept a data URI from the form. Stable IDs are airline-scoped. */
    public static function serviceLogos(array $in,array $old): array {
        $old=$old['service_logos']??[];
        if (!isset($in['service_logos_present'])) return $old;
        $rows=$in['service_logos']??[];
        if (!is_array($rows)||count($rows)>self::SERVICE_LOGO_LIMIT) Fids::fail('service_logo_limit');
        $out=[];$size=0;
        foreach ($rows as $id=>$row) {
            if (!is_string($id)||!preg_match('/^s-[a-f0-9]{20}$/D',$id)||!is_array($row)) Fids::fail('invalid');
            $name=Fids::text($row,'name',60,true);
            $logo=self::upload('service_logo_'.$id)??($old[$id]['logo']??'');
            if (!$logo||!self::isLogo($logo)) Fids::fail('service_logo_required');
            $size+=strlen($logo);
            if (strlen($logo)>220000||$size>600000) Fids::fail('service_logo_limit');
            $out[$id]=compact('name','logo');
        }
        return $out;
    }

    public static function isLogo(string $value): bool {
        return strlen($value)<=699080 && (str_starts_with($value,'data:image/png;base64,')
            || str_starts_with($value,'data:image/svg+xml;base64,'));
    }

    public static function logoInfo(string $url): array {
        if (!self::isLogo($url)) return [];
        [$prefix,$encoded]=explode(',',$url,2);
        $bytes=base64_decode($encoded,true);
        if ($bytes===false) return [];
        if (str_starts_with($prefix,'data:image/png')) {
            $info=@getimagesizefromstring($bytes);
            return $info?['PNG',strlen($bytes),$info[0].' × '.$info[1].' px']:[];
        }
        // The SVG was sanitized on upload. Read only the root geometry, without parsing XML here.
        $dimensions='';
        if (preg_match('/<svg\b[^>]*>/', $bytes,$tag)) {
            if (preg_match('/\bwidth="([0-9.e+-]+)(?:px)?"/i',$tag[0],$w)
                && preg_match('/\bheight="([0-9.e+-]+)(?:px)?"/i',$tag[0],$h)) $dimensions=$w[1].' × '.$h[1].' px';
            elseif (preg_match('/\bviewBox="([^"]+)"/i',$tag[0],$box)) {
                $values=preg_split('/[\s,]+/',trim($box[1]));
                if (count($values)===4 && is_numeric($values[2]) && is_numeric($values[3]))
                    $dimensions=$values[2].' × '.$values[3].' (viewBox)';
            }
        }
        return ['SVG',strlen($bytes),$dimensions];
    }

    public static function logo(string $bytes): string {
        if ($bytes===''||strlen($bytes)>self::LOGO_MAX) Fids::fail('logo_image');
        $info=@getimagesizefromstring($bytes);
        if ($info && in_array($info[2],[IMAGETYPE_PNG,IMAGETYPE_JPEG],true)) {
            $png=self::raster($bytes,$info,640,1024,1048576,false);
            if(strlen($png)>150000) Fids::fail('logo_output_size');
            return 'data:image/png;base64,'.base64_encode($png);
        }
        if (!preg_match('/<svg\b/i',$bytes)) Fids::fail('logo_format');
        // Reuse the platform's strict, bounded SVG parser; reject active content, external
        // resources and unsupported SVG features. Serve only via an img data URI.
        if(!is_readable(__DIR__.'/MediaValidationException.php') || !is_readable(__DIR__.'/MerchantSvgSanitizer.php')) Fids::fail('logo_processing');
        require_once __DIR__.'/MediaValidationException.php';
        require_once __DIR__.'/MerchantSvgSanitizer.php';
        try { $clean=MerchantSvgSanitizer::sanitize($bytes); }
        catch (MediaValidationException $error) {
            Fids::fail(match ($error->errorKey) {
                'merchant.svg_dimensions_invalid'=>'logo_dimensions',
                'merchant.svg_malformed'=>'logo_invalid_data',
                'merchant.svg_unavailable'=>'logo_processing',
                default=>'logo_svg',
            });
        }
        return 'data:image/svg+xml;base64,'.base64_encode($clean);
    }

    public static function poster(string $bytes): string {
        if ($bytes===''||strlen($bytes)>self::POSTER_MAX) Fids::fail('poster_image');
        $info=@getimagesizefromstring($bytes);
        if (!$info||!in_array($info[2],[IMAGETYPE_PNG,IMAGETYPE_JPEG],true)) Fids::fail('poster_image');
        return self::raster($bytes,$info,1920,4096,12000000,true);
    }

    private static function raster(string $bytes,array $info,int $output,int $edge,int $pixels,bool $poster): string {
        $error=$poster?'poster_image':'logo_image';
        [$w,$h]=$info;
        if (!$w||!$h||max($w,$h)>$edge||$w*$h>$pixels) Fids::fail($poster?$error:'logo_dimensions');
        if (!function_exists('imagecreatefromstring')) Fids::fail($poster?$error:'logo_processing');
        $im=@imagecreatefromstring($bytes);
        if (!$im) Fids::fail($poster?$error:'logo_invalid_data');
        $scale=min(1,$output/max($w,$h));
        $nw=max(1,(int)round($w*$scale));$nh=max(1,(int)round($h*$scale));
        $out=imagecreatetruecolor($nw,$nh);
        if (!$out) Fids::fail($error);
        // Composite transparency over white, preserve aspect ratio and discard uploaded metadata.
        imagefill($out,0,0,imagecolorallocate($out,255,255,255));
        imagealphablending($out,true);
        imagecopyresampled($out,$im,0,0,0,0,$nw,$nh,$w,$h);
        if ($poster) {
            foreach ([88,78,68,58,48] as $quality) {
                ob_start();imagejpeg($out,null,$quality);$result=ob_get_clean();
                if (is_string($result)&&strlen($result)<=self::POSTER_OUTPUT) return $result;
            }
            Fids::fail($error);
        }
        ob_start();imagepng($out);return ob_get_clean();
    }

    private static function directory(): string {return __DIR__.'/../storage/fids-posters';}

    public static function savePoster(string $jpg): string {
        $hash=hash('sha256',$jpg);
        $dir=self::directory();
        if (!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir)) Fids::fail('poster_storage');
        $file=$dir.'/'.$hash.'.jpg';
        if (is_file($file)&&self::loadPoster($hash)===$jpg) return $hash;
        $temp=@tempnam($dir,'.upload-');
        if (!$temp) Fids::fail('poster_storage');
        try {
            if (file_put_contents($temp,$jpg,LOCK_EX)!==strlen($jpg)||!@rename($temp,$file)) Fids::fail('poster_storage');
        } finally {if(is_file($temp)) @unlink($temp);}
        return $hash;
    }

    public static function posterInventory(\PDO $db): array {
        $referenced=[];
        $sql="SELECT JSON_UNQUOTE(JSON_EXTRACT(payload,'$.poster')) AS hash FROM fd_notices
            UNION SELECT JSON_UNQUOTE(JSON_EXTRACT(before_json,'$.poster')) FROM fd_audit WHERE action='notices'
            UNION SELECT JSON_UNQUOTE(JSON_EXTRACT(after_json,'$.poster')) FROM fd_audit WHERE action='notices'";
        foreach (Database::all($db,$sql) as $row) {
            if (is_string($row['hash']) && preg_match('/^[0-9a-f]{64}$/D',$row['hash'])) $referenced[$row['hash']]=true;
        }
        $stored=$bytes=$used=$candidates=0;
        $dir=self::directory();
        if (is_dir($dir) && !is_link($dir)) {
            foreach (new \DirectoryIterator($dir) as $file) {
                if ($file->isLink() || !$file->isFile() || !preg_match('/^([0-9a-f]{64})\.jpg$/D',$file->getFilename(),$match)) continue;
                try {$size=$file->getSize();$age=time()-$file->getMTime();}
                catch (\RuntimeException) {continue;}
                $stored++;
                $bytes+=$size;
                if (isset($referenced[$match[1]])) $used++;
                elseif ($age>7*86400) $candidates++;
            }
        }
        return ['poster_stored'=>$stored,'poster_size'=>$bytes,'poster_referenced'=>$used,'poster_candidates'=>$candidates];
    }

    public static function loadPoster(string $hash): ?string {
        if (!preg_match('/^[0-9a-f]{64}$/D',$hash)) return null;
        $file=self::directory().'/'.$hash.'.jpg';
        if (!is_file($file)||is_link($file)) return null;
        $bytes=@file_get_contents($file,false,null,0,self::POSTER_OUTPUT+1);
        return is_string($bytes)&&strlen($bytes)<=self::POSTER_OUTPUT&&hash_equals($hash,hash('sha256',$bytes))?$bytes:null;
    }
}
