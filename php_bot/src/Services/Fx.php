<?php
declare(strict_types=1);

namespace PostAssist\Services;

/**
 * 💱 So'm → dollar kursi: O'zbekiston Markaziy banki (cbu.uz) rasmiy kursi, kalitsiz.
 * Kurs `bot_settings` da kesh (12 soat), cron o'zi yangilaydi — sana/yil almashishiga bog'liq emas.
 * Manba ishlamasa: oxirgi saqlangan kurs, u ham yo'q bo'lsa config 'uzs_per_usd' (standart 12 700).
 */
final class Fx
{
    public const URL = 'https://cbu.uz/uz/arkhiv-kursov-valyut/json/USD/';
    public const TTL = 43200;      // 12 soat
    public const RETRY = 1800;     // xato bo'lsa 30 daqiqadan keyin qayta
    public const FALLBACK = 12700.0;
    private const KEY = 'fx_usd_uzs';

    /** @var callable|null fn(string $key, ?string $value = null): ?string */
    public $store;
    /** @var callable|null fn(): int unix vaqt */
    public $clock;
    /** @var callable|null fn(string $url): ?string — testda almashtiriladi */
    public $http;
    /** @var float config 'uzs_per_usd' */
    public $fallback = self::FALLBACK;

    public function __construct(float $fallback = self::FALLBACK)
    {
        $this->fallback = $fallback > 1000 ? $fallback : self::FALLBACK;
    }

    private function now(): int
    {
        return $this->clock ? (int) ($this->clock)() : time();
    }

    /** @return array{r:float,t:int,try:int} */
    private function cached(): array
    {
        $raw = $this->store ? (string) ($this->store)(self::KEY) : '';
        $j = $raw !== '' ? json_decode($raw, true) : null;
        return ['r' => (float) ($j['r'] ?? 0), 't' => (int) ($j['t'] ?? 0), 'try' => (int) ($j['try'] ?? 0)];
    }

    private function save(float $r, int $t, int $try): void
    {
        if ($this->store) {
            ($this->store)(self::KEY, json_encode(['r' => $r, 't' => $t, 'try' => $try]));
        }
    }

    /** 1 dollar necha so'm. Yangi bo'lmasa o'zi yangilaydi (xato bo'lsa — eski qiymat). */
    public function rate(): float
    {
        $c = $this->cached();
        $now = $this->now();
        $fresh = $c['r'] > 0 && $now - $c['t'] < self::TTL;
        if (!$fresh && $now - $c['try'] >= self::RETRY) {
            $new = $this->fetch();
            if ($new !== null) {
                $this->save($new, $now, $now);
                return $new;
            }
            $this->save($c['r'], $c['t'], $now); // urinish belgisi: har so'rovda tarmoqqa chiqmaslik uchun
        }
        return $c['r'] > 0 ? $c['r'] : $this->fallback;
    }

    /** Cron: kurs eskirgan bo'lsa yangilaydi. */
    public function refresh(): void
    {
        $this->rate();
    }

    private function fetch(): ?float
    {
        $body = $this->http ? ($this->http)(self::URL) : $this->get(self::URL);
        $j = is_string($body) ? json_decode($body, true) : null;
        $v = is_array($j) && isset($j[0]['Rate']) ? (float) str_replace([' ', ','], ['', '.'], (string) $j[0]['Rate']) : 0.0;
        return $v >= 5000 && $v <= 50000 ? $v : null; // g'alati qiymat — rad (kursni buzmaslik uchun)
    }

    private function get(string $url): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        $out = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $code === 200 && is_string($out) ? $out : null;
    }

    /** So'mni dollarga (kamida 1). */
    public function toUsd(int $uzs): int
    {
        return max(1, (int) round($uzs / $this->rate()));
    }
}
