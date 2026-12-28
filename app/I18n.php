<?php
declare(strict_types=1);

namespace Wapm;

use DateTimeImmutable;
use DateTimeZone;

final class I18n {
    public const LANGUAGES = ['en' => 'English', 'zh' => '中文', 'it' => 'Italiano'];
    private static array $catalogs = [];
    private static string $language = 'en';

    public static function normalize(mixed $language): ?string {
        if (!is_string($language)) return null;
        $base = strtolower(explode('-', str_replace('_', '-', $language))[0]);
        return isset(self::LANGUAGES[$base]) ? $base : null;
    }

    public static function detect(string $header): string {
        $choices = [];
        foreach (explode(',', substr($header, 0, 2048)) as $index => $part) {
            if (!preg_match('/^\s*([a-zA-Z*-]+)(?:\s*;\s*q=(0(?:\.\d{1,3})?|1(?:\.0{1,3})?))?\s*$/D', $part, $match)) continue;
            $quality = isset($match[2]) ? (float)$match[2] : 1.0;
            if ($quality > 0) $choices[] = ['language' => $match[1], 'quality' => $quality, 'index' => $index];
        }
        usort($choices, static fn(array $a, array $b): int => ($b['quality'] <=> $a['quality']) ?: ($a['index'] <=> $b['index']));
        foreach ($choices as $choice) {
            $supported = self::normalize($choice['language']);
            if ($supported !== null) return $supported;
        }
        return 'en';
    }

    public static function resolve(?array $user, mixed $cookie, string $header): string {
        // Saved choices win over detection; NULL means no account choice yet.
        if ($user !== null) return self::normalize($user['preferred_language'] ?? null) ?? self::normalize($cookie) ?? self::detect($header);
        return self::normalize($cookie) ?? self::detect($header);
    }

    public static function initialize(?array $user): void {
        self::$language = self::resolve($user, $_COOKIE['fids_language'] ?? null, (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
    }

    public static function set(string $language): void { self::$language = self::normalize($language) ?? 'en'; }
    public static function language(): string { return self::$language; }
    public static function htmlLanguage(): string { return self::$language === 'zh' ? 'zh-CN' : self::$language; }

    public static function catalog(string $language): array {
        $language = self::normalize($language) ?? 'en';
        if (!isset(self::$catalogs[$language])) {
            $path = dirname(__DIR__) . '/lang/' . $language . '.php';
            self::$catalogs[$language] = is_file($path) ? require $path : [];
        }
        return self::$catalogs[$language];
    }

    public static function t(string $key, ?string $language = null, array $values = []): string {
        $language = self::normalize($language ?? self::$language) ?? 'en';
        $text = self::catalog($language)[$key] ?? self::catalog('en')[$key] ?? $key;
        foreach ($values as $name => $value) $text = str_replace('{' . $name . '}', (string)$value, $text);
        return $text;
    }

    public static function e(string $key, array $values = []): string { return View::e(self::t($key, null, $values)); }

}
