<?php
declare(strict_types=1);
namespace Wapm;

/** Diagnostic fields contain identifiers only, never parser text, paths or file content. */
final class MediaValidationException extends \InvalidArgumentException {
    public function __construct(public readonly string $errorKey,public readonly string $stage,public readonly ?string $detectedMime=null) {
        parent::__construct(I18n::t($errorKey));
    }
    public function diagnostic(): array {
        return ['build'=>Fids::BUILD,'error_key'=>preg_match('/^merchant\.[a-z_]+$/D',$this->errorKey)?$this->errorKey:'merchant.svg_invalid',
            'stage'=>preg_match('/^[a-z_]{1,40}$/D',$this->stage)?$this->stage:'unknown',
            'detected_mime'=>is_string($this->detectedMime) && preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]{1,60}$~D',$this->detectedMime)?$this->detectedMime:'unknown'];
    }
    public function log(): void { error_log('WAPM SVG rejection: '.json_encode($this->diagnostic(),JSON_UNESCAPED_SLASHES)); }
}
