<?php
declare(strict_types=1);

namespace PostAssist;

use PostAssist\Services\PostRender;

/** Klaviaturalar. Callback ma'lumoti qisqa va qat'iy formatda (Router faqat shu shakllarni qabul qiladi). */
final class Keyboards
{
    public static function main(string $lang, bool $admin, bool $ai = false, ?string $miniApp = null): array
    {
        $t = static fn (string $k) => ['text' => I18n::t($k, $lang)];
        // bitta tekis ro'yxat, 2 tadan qator — yolg'iz «osilib» qolgan tugma bo'lmaydi
        $all = [$t('btn_create_content')];
        if ($ai) {
            $all[] = $t('btn_ai_post');
        }
        array_push($all, $t('btn_my_channels'), $t('btn_scheduled'), $t('btn_statistics'), $t('btn_settings'));
        // Mini App bu yerda yo'q: u Telegram'ning «Mini App» menyu tugmasida (setup.php o'rnatadi) — ikki marta turmasin
        if ($admin) {
            $all[] = $t('btn_admin');
        }
        $rows = array_chunk($all, 2);
        return ['keyboard' => $rows, 'resize_keyboard' => true, 'is_persistent' => true];
    }

    /** Bosh menyu (inline): «🏠 Bosh menyu» bosilganda xabar shu ko'rinishga tahrirlanadi. */
    public static function homeInline(string $lang, bool $admin, bool $ai = false): array
    {
        $b = static fn (string $k, string $cb) => self::btn(I18n::t($k, $lang), $cb);
        $all = [$b('btn_create_content', 'p:new')];
        if ($ai) {
            $all[] = $b('btn_ai_post', 'm:ai');
        }
        array_push($all, $b('btn_my_channels', 'ch:list'), $b('btn_scheduled', 'q:list'), $b('btn_statistics', 'st:show'), $b('btn_settings', 'set:show'));
        $rows = array_chunk($all, 2);
        $rows[] = [$b('btn_plans', 'pl:show')];
        if ($admin) {
            $rows[] = [$b('btn_admin', 'a:stats')];
        }
        return self::inline($rows);
    }

    /** Pastki navigatsiya qatori: [◀️ Orqaga] [🏠 Menyu] (orqaga bo'lmasa faqat menyu). */
    public static function navRow(string $lang, ?string $back = null): array
    {
        $row = [];
        if ($back !== null) {
            $row[] = self::btn(I18n::t('btn_back', $lang), $back);
        }
        $row[] = self::btn(I18n::t('btn_home', $lang), 'm:home');
        return $row;
    }

    public static function nav(string $lang, ?string $back = null): array
    {
        return self::inline([self::navRow($lang, $back)]);
    }

    public static function aiStyles(string $lang): array
    {
        $b = static fn (string $s) => self::btn(I18n::t('btn_ai_' . $s, $lang), 'ai:s:' . $s);
        return self::inline([[$b('news'), $b('sales')], [$b('fun'), $b('useful')], [$b('short')], self::navRow($lang)]);
    }

    public static function aiEdits(string $lang): array
    {
        $b = static fn (string $a) => self::btn(I18n::t('btn_aie_' . $a, $lang), 'ai:e:' . $a);
        return self::inline([[$b('improve'), $b('shorten')], [$b('emoji'), $b('rewrite')], [$b('fix'), $b('tags')], [$b('cta')], [$b('tr_uz'), $b('tr_ru'), $b('tr_en')],
            [self::btn(I18n::t('btn_back', $lang), 'p:back')]]);
    }

    /**
     * Tugmalarni 2 tadan qatorga teradi; toq qolgan oxirgi tugma yoniga bitta tugmali `$tail` qo'shiladi
     * (aks holda `$tail` alohida qator). Natija — qatorlar ro'yxati.
     * @param array<int, array> $buttons @param array<int, array> $tail
     */
    public static function grid(array $buttons, array $tail = []): array
    {
        $rows = array_chunk(array_values($buttons), 2);
        if ($tail) {
            $n = count($rows);
            if ($n > 0 && count($rows[$n - 1]) === 1 && count($tail) === 1) {
                $rows[$n - 1][] = $tail[0];
            } else {
                $rows[] = array_values($tail);
            }
        }
        return $rows;
    }

    public static function inline(array $rows): array
    {
        return ['inline_keyboard' => array_values(array_filter($rows))];
    }

    public static function btn(string $text, string $data): array
    {
        return ['text' => $text, 'callback_data' => $data];
    }

    public static function languages(?string $lang = null): array
    {
        $row = [];
        foreach (I18n::NAMES as $code => $name) {
            $row[] = self::btn($name, 'lang:' . $code);
        }
        return self::inline($lang !== null ? [$row, self::navRow($lang, 'set:show')] : [$row]);
    }

    /** Sozlamalar markazi: Hisob (tarif, promo, taklif) · Sozlash (til, vaqt, jamoa) · Yordam / Mini App. */
    public static function settings(string $lang, string $tier = 'free'): array
    {
        $b = static fn (string $k, string $d) => self::btn(I18n::t($k, $lang), $d);
        $plan = in_array($tier, ['free'], true) ? 'btn_set_upgrade' : 'btn_set_plan';
        return self::inline([
            [$b($plan, 'pl:show'), $b('btn_promo', 'promo:ask')],
            [$b('btn_lang', 'set:lang'), $b('btn_timezone', 'set:tz')],
            [$b('btn_team', 'set:team'), $b('btn_invite', 'ref:show')],
            [$b('btn_feedback', 'fb:start'), $b('btn_help', 'set:help')], // 💬 taklif / xato — sozlamalar oxirida, yordam yonida
            [self::btn(I18n::t('btn_home', $lang), 'm:home')],
        ]);
    }

    /** To'lov / promo muvaffaqiyatidan keyin: keyingi qadam. */
    public static function afterPay(string $lang): array
    {
        return self::inline([
            [self::btn(I18n::t('btn_new_post', $lang), 'p:new'), self::btn(I18n::t('btn_set_plan', $lang), 'pl:show')],
            self::navRow($lang),
        ]);
    }

    public static function channels(array $channels, string $lang, bool $canAdd): array
    {
        $rows = [];
        foreach ($channels as $c) {
            $rows[] = [self::btn('🗑 ' . mb_substr((string) ($c['title'] ?: $c['channel_id']), 0, 40), 'ch:del:' . (int) $c['id'])];
        }
        if ($canAdd) {
            $rows[] = [self::btn(I18n::t('btn_ch_add', $lang), 'ch:add')];
        }
        $rows[] = [self::btn(I18n::t('btn_mk_market', $lang), 'mk:home'), self::btn(I18n::t('btn_rss', $lang), 'rss:show')];
        if ($channels) {
            $rows[] = [self::btn(I18n::t('btn_slots', $lang), 'ch:sl')];
        }
        $rows[] = self::navRow($lang);
        return self::inline($rows);
    }

    public static function confirm(string $lang, string $yesData, string $backData): array
    {
        return self::inline([[self::btn(I18n::t('btn_yes_delete', $lang), $yesData), self::btn(I18n::t('btn_back', $lang), $backData)]]);
    }

    public static function pickChannel(array $channels, string $lang): array
    {
        $rows = [];
        foreach ($channels as $c) {
            $rows[] = [self::btn('📢 ' . mb_substr((string) ($c['title'] ?: $c['channel_id']), 0, 40), 'p:ch:' . (int) $c['id'])];
        }
        $rows[] = [self::btn(I18n::t('btn_cancel', $lang), 'p:cancel')];
        return self::inline($rows);
    }

    /** Avto-o'chirish variantlari (daqiqa). */
    public const AUTO_DELETE = [60, 360, 720, 1440, 2880];
    /** /timezone tezkor tugmalari: IANA nomi => yorliq. */
    public const TIMEZONES = [
        'Asia/Tashkent' => '🇺🇿 Toshkent', 'Asia/Almaty' => '🇰🇿 Almaty', 'Asia/Bishkek' => '🇰🇬 Bishkek',
        'Asia/Dushanbe' => '🇹🇯 Dushanbe', 'Europe/Moscow' => '🇷🇺 Moskva', 'Europe/Istanbul' => '🇹🇷 Istanbul',
        'Asia/Dubai' => '🇦🇪 Dubai', 'Asia/Seoul' => '🇰🇷 Seul', 'Europe/Berlin' => '🇩🇪 Berlin',
        'Europe/London' => '🇬🇧 London', 'America/New_York' => '🇺🇸 New York', 'UTC' => '🌐 UTC',
    ];

    /** @return array<int, array<int, array<string,string>>> preview ostidagi boshqaruv qatorlari (ixcham, 5 tugma) */
    public static function previewRows(string $lang, bool $aiAgain = false, ?string $miniApp = null): array
    {
        $rows = [
            [self::btn(I18n::t('btn_send_now', $lang), 'p:now'), self::btn(I18n::t('btn_set_time', $lang), 'p:time')],
            [self::btn(I18n::t('btn_more', $lang), 'p:more'), self::btn(I18n::t('btn_edit', $lang), 'p:edit')],
        ];
        $extra = [];
        if ($aiAgain) {
            $extra[] = self::btn(I18n::t('btn_ai_again', $lang), 'ai:again');
        }
        if ($miniApp !== null) {
            $extra[] = ['text' => I18n::t('btn_miniapp_continue', $lang), 'web_app' => ['url' => $miniApp]];
        }
        return array_merge($rows, self::grid($extra, [self::btn(I18n::t('btn_cancel', $lang), 'p:cancel')]));
    }

    /**
     * «⚙️ Qo'shimcha»: guruhlab, 2 ustunda — kontent (tugma, reaksiya, yashirin matn, izohlar), vaqt (takror, avto-o'chirish),
     * yuborish sozlamalari, keyin AI/kanallar va oxirida [💾 Shablon] [◀️ Orqaga].
     * @param array{0:int,1:int} $extra [boshqa kanallar soni, tanlangan qo'shimchalar]
     */
    public static function more(string $lang, array $draft, bool $album, bool $ai = false, array $extra = [0, 0]): array
    {
        $poll = ($draft['type'] ?? '') === 'poll';
        $on = PostRender::options($draft['options'] ?? null);
        $o = static function (string $k) use ($on, $lang) {
            return self::btn((in_array($k, $on, true) ? '✅ ' : '') . I18n::t('btn_o_' . $k, $lang), 'p:o_' . $k);
        };
        $content = [];
        if (!$album) {
            $has = !empty($draft['button_url']);
            $content[] = self::btn(I18n::t($has ? 'btn_remove_button' : 'btn_add_button', $lang), $has ? 'p:btndel' : 'p:btn');
            $content[] = self::btn((!empty($draft['reactions']) ? '✅ ' : '') . I18n::t('btn_reactions', $lang), 'p:rx');
            $hasH = PostRender::hidden($draft['hidden'] ?? null) !== null;
            $content[] = self::btn(I18n::t($hasH ? 'btn_hidden_del' : 'btn_hidden', $lang), $hasH ? 'p:hddel' : 'p:hidden');
            $content[] = $o('comments');
        }
        $time = [self::btn(I18n::t('btn_repeat', $lang), 'p:rep'),
            self::btn((!empty($draft['delete_after']) ? '✅ ' : '') . I18n::t('btn_autodelete', $lang), 'p:ad')];
        $send = $album ? [$o('silent'), $o('protect'), $o('pin')] : [$o('silent'), $o('nopreview'), $o('pin'), $o('protect')];
        if (in_array((string) ($draft['type'] ?? ''), PostRender::VISUAL, true)) {
            $send[] = $o('spoiler');
            $send[] = $o('above');
        }
        if ($poll && PostRender::pollData($draft)['quiz'] === null) {
            $send[] = $o('multi');
        }
        $tools = [];
        if (($extra[0] ?? 0) > 0) {
            $tools[] = self::btn(I18n::t('btn_mc', $lang) . (($extra[1] ?? 0) > 0 ? ' (+' . (int) $extra[1] . ')' : ''), 'p:mc');
        }
        if ($ai && !$poll && trim(Html::plain((string) ($draft['text'] ?? ''))) !== '') {
            $tools[] = self::btn(I18n::t('btn_ai_edit', $lang), 'p:ai');
        }
        // guruhlar ketma-ket, 2 tadan; toq qolsa «Orqaga» oxirgi tugma yoniga tushadi
        $all = array_merge($content, $time, $send, $tools, [self::btn(I18n::t('btn_tpl_save', $lang), 'p:tsave')]);
        return self::inline(self::grid($all, [self::btn(I18n::t('btn_back', $lang), 'p:back')]));
    }

    public static function repeat(string $lang): array
    {
        return self::inline([
            [self::btn(I18n::t('btn_rep_daily', $lang), 'pr:daily'), self::btn(I18n::t('btn_rep_weekly', $lang), 'pr:weekly')],
            [self::btn(I18n::t('btn_rep_monthly', $lang), 'pr:monthly'), self::btn(I18n::t('btn_rep_twice', $lang), 'pr:twice')],
            [self::btn(I18n::t('btn_rep_workdays', $lang), 'pr:workdays')],
            [self::btn(I18n::t('btn_rep_int2', $lang), 'pr:int2'), self::btn(I18n::t('btn_rep_int3', $lang), 'pr:int3')],
            [self::btn(I18n::t('btn_rep_none', $lang), 'pr:none'), self::btn(I18n::t('btn_back', $lang), 'p:back')],
        ]);
    }

    public static function reactions(string $lang): array
    {
        $rows = [];
        foreach (PostRender::REACTION_SETS as $i => $set) {
            $rows[] = [self::btn(str_replace(',', ' ', $set), 'px:' . $i)];
        }
        $rows[] = [self::btn(I18n::t('btn_rx_custom', $lang), 'px:c'), self::btn(I18n::t('btn_rx_none', $lang), 'px:none')];
        $rows[] = [self::btn(I18n::t('btn_back', $lang), 'p:back')];
        return self::inline($rows);
    }

    public static function autoDelete(string $lang): array
    {
        $b = static function (int $min) use ($lang): array {
            return self::btn(I18n::t('ad_hours', $lang, ['h' => intdiv($min, 60)]), 'pa:' . $min);
        };
        return self::inline([
            [$b(60), $b(360), $b(720)],
            [$b(1440), $b(2880)],
            [self::btn(I18n::t('btn_ad_none', $lang), 'pa:0'), self::btn(I18n::t('btn_back', $lang), 'p:back')],
        ]);
    }

    public static function timezones(string $lang): array
    {
        $rows = [];
        $row = [];
        foreach (self::TIMEZONES as $id => $label) {
            $row[] = self::btn($label, 'tz:' . $id);
            if (count($row) === 3) {
                $rows[] = $row;
                $row = [];
            }
        }
        if ($row) {
            $rows[] = $row;
        }
        $rows[] = self::navRow($lang, 'set:show');
        return self::inline($rows);
    }

    /** Admin paneli tugmalari. */
    public static function admin(string $lang): array
    {
        return self::inline([
            [self::btn(I18n::t('btn_adm_promos', $lang), 'a:promos'), self::btn(I18n::t('btn_adm_links', $lang), 'a:links')],
            [self::btn(I18n::t('btn_adm_bc', $lang), 'a:bc'), self::btn(I18n::t('btn_adm_fs', $lang), 'a:fs')],
            [self::btn(I18n::t('btn_adm_rc', $lang), 'a:rc'), self::btn(I18n::t('btn_adm_look', $lang), 'a:look')],
            [self::btn(I18n::t('btn_adm_fb', $lang), 'a:fb'), self::btn(I18n::t('btn_adm_help', $lang), 'a:help')],
            [self::btn(I18n::t('btn_refresh', $lang), 'a:stats'), self::btn(I18n::t('btn_home', $lang), 'm:home')],
        ]);
    }

    public static function times(string $lang): array
    {
        return self::inline([
            [self::btn(I18n::t('btn_t_1h', $lang), 't:1h'), self::btn(I18n::t('btn_t_slot', $lang), 't:slot')],
            [self::btn(I18n::t('btn_t_today18', $lang), 't:today18'), self::btn(I18n::t('btn_t_tom09', $lang), 't:tom09')],
            [self::btn(I18n::t('btn_back', $lang), 'p:back')],
        ]);
    }

    public static function queue(array $posts, string $lang, \DateTimeZone $tz): array
    {
        $rows = [];
        foreach ($posts as $p) {
            $when = (new \DateTimeImmutable((string) $p['scheduled_time'], new \DateTimeZone('UTC')))->setTimezone($tz)->format('d.m H:i');
            $label = $when . ' · ' . mb_substr((string) ($p['channel_title'] ?? ''), 0, 24);
            $icon = !empty($p['recurrence_type']) ? '🔄 ' : ($p['post_type'] === 'album' ? '🖼 ' : '📄 ');
            $rows[] = [self::btn($icon . $label, 'q:v:' . (int) $p['id'])];
        }
        $rows[] = [self::btn(I18n::t('btn_sent_list', $lang), 's:list')];
        $rows[] = [self::btn(I18n::t('btn_new_post', $lang), 'p:new'), self::btn(I18n::t('btn_home', $lang), 'm:home')];
        return self::inline($rows);
    }

    public static function queueItem(int $id, string $lang): array
    {
        $b = static fn (string $k, string $d) => self::btn(I18n::t($k, $lang), $d);
        return self::inline([
            [$b('btn_q_now', 'q:now:' . $id), $b('btn_q_time', 'q:t:' . $id)],
            [$b('btn_q_copy', 'q:cp:' . $id), $b('btn_q_del', 'q:d:' . $id)],
            self::navRow($lang, 'q:list'),
        ]);
    }
}
