<?php
declare(strict_types=1);
namespace Wapm;

final class FidsNoticeScope {
    public const GLOBAL_TARGETS=[
        'airport'=>'','terminal'=>'','gate'=>'','counter'=>'','belt'=>'','target_mode'=>'',
        'flight'=>0,'screen'=>0,'screens'=>[],'devices'=>[],'notice_counters'=>[],'any_target'=>false,
    ];

    /** Blank terminal means an airport-wide profile, optionally limited to a chosen set. */
    public static function terminalMatches(string $terminal,array $profile): bool {
        if ($terminal==='') return true;
        if (($profile['terminal']??'')!=='') return $profile['terminal']===$terminal;
        if (!in_array($profile['mode']??'', ['departures','arrivals','announcement','checkin_directory'],true)) return false;
        return empty($profile['terminals']) || in_array($terminal,$profile['terminals'],true);
    }

    public static function isGlobal(array $notice): bool {
        if (isset($notice['audience'])) return $notice['audience']==='global';
        // V6 and V6.1 could store a mode with a globally scoped notice.
        // Old records with any concrete local target remain restricted.
        foreach (array_diff_key(self::GLOBAL_TARGETS,['target_mode'=>true]) as $field=>$empty) {
            if (!empty($notice[$field])) return false;
        }
        return true;
    }

    public static function kind(array $notice): string {
        if (self::isGlobal($notice)) return 'global';
        if (($notice['audience']??'')==='broadcast') return 'broadcast';
        foreach (array_diff_key(self::GLOBAL_TARGETS,['airport'=>true,'terminal'=>true]) as $field=>$empty)
            if (!empty($notice[$field])) return 'local';
        return 'broadcast';
    }

    public static function effective(array $notice): array {
        $kind=self::kind($notice);
        if ($kind==='global') return ['audience'=>'global']+self::GLOBAL_TARGETS+$notice;
        if ($kind==='broadcast') return ['audience'=>'broadcast']+array_diff_key(self::GLOBAL_TARGETS,['airport'=>true,'terminal'=>true])+$notice+self::GLOBAL_TARGETS;
        return ['audience'=>'local']+$notice+self::GLOBAL_TARGETS;
    }
}
