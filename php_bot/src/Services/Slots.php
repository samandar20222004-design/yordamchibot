<?php
declare(strict_types=1);

namespace PostAssist\Services;

use DateTimeImmutable;
use DateTimeZone;
use PostAssist\Db;

/**
 * 📥 Navbat jadvali (Buffer/Planly uslubi): kanal uchun kunlik soatlar (masalan 09:00, 13:00, 19:00).
 * «Navbatga» bosilganda post shu kanalning keyingi BO'SH soatiga qo'yiladi (shu daqiqada boshqa post bo'lmasa).
 * Soatlar egasining vaqt mintaqasida; bazada `channels.slots` — kun boshidan daqiqalar, vergul bilan.
 */
final class Slots
{
    public const MAX = 12;
    private const LOOKAHEAD_DAYS = 60;

    /** «9:00, 13:30 19» → [540, 810, 1140] (tartiblangan, takrorsiz). Xato bo'lsa null; bo'sh/0 — []. */
    public static function parse(string $text): ?array
    {
        $text = trim($text);
        if ($text === '' || $text === '0' || $text === '-') {
            return [];
        }
        if (!preg_match_all('/(?<!\d)(\d{1,2})(?:[:.](\d{2}))?(?!\d)/', $text, $m, PREG_SET_ORDER)) {
            return null;
        }
        $out = [];
        foreach ($m as $x) {
            $h = (int) $x[1];
            $i = isset($x[2]) && $x[2] !== '' ? (int) $x[2] : 0;
            if ($h > 23 || $i > 59) {
                return null;
            }
            $out[$h * 60 + $i] = true;
        }
        $out = array_keys($out);
        sort($out);
        return count($out) > self::MAX ? null : $out;
    }

    public static function decode(?string $csv): array
    {
        $out = [];
        foreach (explode(',', (string) $csv) as $v) {
            if ($v !== '' && ctype_digit($v) && (int) $v < 1440) {
                $out[] = (int) $v;
            }
        }
        sort($out);
        return array_values(array_unique($out));
    }

    public static function encode(array $mins): ?string
    {
        return $mins ? implode(',', $mins) : null;
    }

    public static function label(array $mins): string
    {
        return implode(' · ', array_map(static function (int $m): string {
            return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        }, $mins));
    }

    /**
     * Keyingi bo'sh soat (UTC) yoki null. Band: shu kanalda o'sha daqiqaga navbatdagi post bor.
     * @param int $tgChannelId Telegram kanal ID (scheduled_posts.channel_id)
     */
    public static function next(Db $db, int $tgChannelId, array $mins, DateTimeZone $tz, DateTimeImmutable $nowUtc): ?DateTimeImmutable
    {
        if (!$mins) {
            return null;
        }
        $busy = [];
        foreach ($db->all("SELECT scheduled_time FROM scheduled_posts WHERE channel_id = ? AND status IN ('pending', 'processing') AND scheduled_time >= ?",
            [$tgChannelId, $nowUtc->format('Y-m-d H:i:s')]) as $r) {
            $busy[substr((string) $r['scheduled_time'], 0, 16)] = true;
        }
        $utc = new DateTimeZone('UTC');
        $localNow = $nowUtc->setTimezone($tz);
        $day = $localNow->setTime(0, 0, 0);
        for ($d = 0; $d < self::LOOKAHEAD_DAYS; $d++) {
            foreach ($mins as $m) {
                $local = $day->setTime(intdiv($m, 60), $m % 60, 0);
                if ($local->getTimestamp() - $nowUtc->getTimestamp() < TimeParser::MIN_AHEAD_SEC) {
                    continue;
                }
                $u = $local->setTimezone($utc);
                if (!isset($busy[$u->format('Y-m-d H:i')])) {
                    return $u;
                }
            }
            $day = $day->modify('+1 day');
        }
        return null;
    }
}
