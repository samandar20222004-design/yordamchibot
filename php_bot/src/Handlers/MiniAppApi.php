<?php
declare(strict_types=1);

namespace PostAssist\Handlers;

use DateTimeImmutable;
use DateTimeZone;
use PostAssist\App;
use PostAssist\Ctx;
use PostAssist\Html;
use PostAssist\I18n;
use PostAssist\Services\Ai;
use PostAssist\Services\Links;
use PostAssist\Services\Plans;
use PostAssist\Services\PostRender;
use PostAssist\Services\Recurrence;
use PostAssist\Services\Scheduler;
use PostAssist\Services\TimeParser;

/**
 * 📱 Mini App API (api.php). Har so'rov Telegram `initData` imzosi bilan tekshiriladi (HMAC-SHA256, bot tokeni bilan;
 * 24 soatdan eski imzo rad). Foydalanuvchi faqat O'Z kanali va O'Z postlari bilan ishlaydi (IDOR himoyasi).
 * Post yuborishni bot qiladi: «hozir» — darhol (Scheduler::deliver), vaqtli — cron.
 * Javob: [HTTP status, massiv]. Xato: ['ok' => false, 'error' => kod].
 */
final class MiniAppApi
{
    public const AUTH_MAX_AGE = 86400;
    public const UPLOAD_MAX = 10485760; // 10 MB

    /** @return array{0:int,1:array} */
    private const SCALAR_KEYS = ['q', 'text', 'reactions', 'country', 'name', 'code', 'tier', 'cat', 'category', 'time', 'act'];

    public static function handle(App $app, string $action, array $in, string $initData, ?array $file = null): array
    {
        $user = self::verify($initData, $app->config->str('bot_token'), $app->now()->getTimestamp());
        if ($user === null) {
            return [401, ['ok' => false, 'error' => 'auth']];
        }
        $uid = (int) $user['id'];
        $name = trim(((string) ($user['first_name'] ?? '')) . ' ' . ((string) ($user['last_name'] ?? '')));
        $saved = $app->users->upsert($uid, (string) ($user['username'] ?? ''), $name, I18n::detect($user['language_code'] ?? null));
        $ctx = new Ctx($app, $uid, $uid, I18n::norm($saved['lang']), (string) ($user['first_name'] ?? ''), null, null);
        foreach (self::SCALAR_KEYS as $k) {
            if (isset($in[$k]) && !is_scalar($in[$k])) {
                $in[$k] = ''; // buzilgan so'rov: «Array to string» ogohlantirishi o'rniga oddiy validatsiya xatosi
            }
        }
        try {
            switch ($action) {
                case 'me':
                    return [200, self::me($ctx)];
                case 'posts':
                    return [200, self::posts($ctx)];
                case 'post_create':
                    return self::create($ctx, $in);
                case 'post_update':
                    return self::update($ctx, $in);
                case 'post_cancel':
                    $ok = $ctx->can('delete') && $app->posts->cancel($ctx->ownerId(), (int) ($in['id'] ?? 0));
                    return $ok ? [200, ['ok' => true]] : [404, ['ok' => false, 'error' => 'not_found']];
                case 'settings':
                    return self::settings($ctx, $in);
                case 'ai':
                    return self::ai($ctx, $in);
                case 'upload':
                    return self::upload($ctx, $file, !empty($in['any']));
                case 'draft':
                    return [200, self::draft($ctx)];
                case 'admin_stats':
                case 'admin_grant':
                case 'admin_promos':
                case 'admin_promo_create':
                case 'admin_promo_toggle':
                case 'admin_receipts':
                case 'admin_receipt':
                case 'admin_user':
                case 'admin_market_ban':
                    return MiniAdminApi::handle($ctx, $action, $in);
                case 'tz_search':
                    return [200, self::tzSearch($ctx, (string) ($in['q'] ?? ''))];
                case 'comments':
                    return [200, self::comments($ctx)];
                case 'comment_mod':
                    $c = CommentsHandler::applyModeration($ctx, ($in['act'] ?? '') === 'ban' ? 'b' : 'x', (int) ($in['id'] ?? 0));
                    return $c !== null ? [200, ['ok' => true]] : [404, ['ok' => false, 'error' => 'not_found']];
                case 'comment_reply':
                    return self::commentReply($ctx, $in);
                case 'templates':
                    return [200, self::templates($ctx)];
                case 'template':
                    return self::template($ctx, (int) ($in['id'] ?? 0));
                case 'template_save':
                    return self::templateSave($ctx, $in);
                case 'stats':
                    return [200, self::stats($ctx)];
                case 'best_time':
                    return [200, ['ok' => true] + StatsHandler::bestTime($app, $ctx->ownerId(), $ctx->tz())];
                case 'bridge':
                    return MiniAppBridge::run($app, $user, $in);
                case 'bridge_reset':
                    $app->states->clear($uid);
                    return [200, ['ok' => true]];
                case 'sent_list':
                    return [200, self::sentList($ctx)];
                case 'sent_edit':
                    return self::sentEdit($ctx, $in);
                case 'sent_delete':
                    return self::sentDelete($ctx, (int) ($in['id'] ?? 0));
                case 'failed_list':
                    return [200, self::failedList($ctx)];
                case 'post_now':
                    return self::postNow($ctx, (int) ($in['id'] ?? 0));
                case 'post_retry':
                    return self::postRetry($ctx, (int) ($in['id'] ?? 0));
                case 'plans':
                    return [200, self::plans($ctx)];
                case 'invoice':
                    return self::invoice($ctx, $in);
                case 'market':
                    return [200, self::market($ctx, $in)];
                case 'market_view':
                    return self::marketView($ctx, (int) ($in['id'] ?? 0));
                case 'market_threads':
                    return [200, self::marketThreads($ctx)];
                case 'market_thread':
                    return self::marketThread($ctx, (int) ($in['id'] ?? 0));
                case 'market_send':
                    return self::marketSend($ctx, $in);
            }
        } catch (\Throwable $e) {
            $app->log('miniapp ' . $action . ': ' . $e->getMessage());
            return [500, ['ok' => false, 'error' => 'server']];
        }
        return [404, ['ok' => false, 'error' => 'unknown_action']];
    }

    /** Telegram WebApp initData tekshiruvi. Natija — foydalanuvchi massivi yoki null. */
    public static function verify(string $initData, string $botToken, int $nowTs): ?array
    {
        if ($initData === '' || $botToken === '' || strlen($initData) > 8192) {
            return null;
        }
        parse_str($initData, $pairs);
        $hash = (string) ($pairs['hash'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $hash)) {
            return null;
        }
        unset($pairs['hash']);
        ksort($pairs);
        $lines = [];
        foreach ($pairs as $k => $v) {
            if (!is_string($v)) {
                return null;
            }
            $lines[] = $k . '=' . $v;
        }
        $secret = hash_hmac('sha256', $botToken, 'WebAppData', true);
        if (!hash_equals(hash_hmac('sha256', implode("\n", $lines), $secret), $hash)) {
            return null;
        }
        $auth = (int) ($pairs['auth_date'] ?? 0);
        if ($auth <= 0 || $nowTs - $auth > self::AUTH_MAX_AGE || $auth - $nowTs > 300) {
            return null;
        }
        $user = json_decode((string) ($pairs['user'] ?? ''), true);
        return is_array($user) && (int) ($user['id'] ?? 0) > 0 && empty($user['is_bot']) ? $user : null;
    }

    private static function me(Ctx $ctx): array
    {
        $app = $ctx->app;
        $own = $ctx->ownerId();
        $tier = $app->isAdmin($own) ? Plans::ENTERPRISE : $app->tier($own);
        $plan = $app->users->plan($own);
        $lim = $app->isAdmin($own) ? ['channels' => 0, 'queue' => 0] : Plans::limits($tier, $app->config);
        $aiLimit = $app->aiLimit($own);
        $channels = array_map(static function ($c) {
            return ['id' => (int) $c['id'], 'title' => (string) ($c['title'] ?: $c['channel_id']), 'username' => $c['username']];
        }, $app->channels->listFor($own));
        $stats = $app->posts->userStats($own);
        return ['ok' => true,
            'user' => ['id' => $ctx->userId, 'name' => $ctx->firstName, 'lang' => $ctx->lang, 'timezone' => $ctx->tzName(), 'tz_set' => $app->tzChosen($ctx->userId),
                'is_admin' => $app->isAdmin($ctx->userId),
                'phone' => $app->users->isPhoneVerified($ctx->userId) || $app->users->isUzVerified($ctx->userId)],
            'plan' => ['tier' => $tier, 'name' => Plans::NAMES[$tier], 'free' => $app->isFree($own),
                'expires' => ($tier === Plans::PRO || $tier === Plans::ULTRA) && !empty($plan['subscription_expires_at'])
                    ? TimeParser::show((string) $plan['subscription_expires_at'], $ctx->tz()) : null,
                'channels_max' => $lim['channels'], 'queue_max' => $lim['queue']],
            'stats' => $stats + ['channels' => count($channels)],
            'ai' => ['enabled' => $app->ai->enabled(), 'limit' => $aiLimit, 'media' => $app->ai->mediaEnabled(),
                'models' => array_map(static function ($p) {
                    return ['name' => $p['name'], 'model' => $p['model']];
                }, $app->ai->providers()),
                'left' => $aiLimit === 0 ? null : max(0, $aiLimit - $app->aiUsage->usedOn($own, $app->today())),
                'credits' => $app->credits->balance($own)],
            'channels' => $channels,
            'workspace' => $ctx->inTeam() ? ['owner_id' => $own, 'owner' => trim(strip_tags($ctx->workspaceLine())),
                'perms' => array_values(array_filter(['create', 'send_now', 'delete', 'ai'], static function ($p) use ($ctx) {
                    return $ctx->can($p);
                }))] : null,
            'bot' => $app->config->str('bot_username'),
            'now_local' => $app->now()->setTimezone($ctx->tz())->format('Y-m-d\TH:i'),
            'timezones' => array_keys(\PostAssist\Keyboards::TIMEZONES),
            'reaction_sets' => PostRender::REACTION_SETS,
            'auto_delete' => \PostAssist\Keyboards::AUTO_DELETE,
        ];
    }

    /** 💎 Tariflar: har tarif uchun limitlar va 4 muddat (Stars narxi, tejam), so'mda to'lash botda. */
    private static function plans(Ctx $ctx): array
    {
        $app = $ctx->app;
        $cat = Plans::catalog($app->config);
        $tiers = [];
        foreach ([Plans::FREE, Plans::PRO, Plans::ULTRA] as $t) {
            $lim = Plans::limits($t, $app->config);
            $row = ['tier' => $t, 'name' => Plans::NAMES[$t], 'channels' => $lim['channels'], 'queue' => $lim['queue'],
                'ai' => Plans::aiDaily($t, $app->config), 'badge' => $t === Plans::FREE, 'team' => $t === Plans::ULTRA ? 2 : 0, 'periods' => []];
            if ($t !== Plans::FREE) {
                $prefix = $t === Plans::ULTRA ? 'u' : '';
                $monthly = $cat[$prefix . '1m']['stars'];
                foreach (Plans::PERIODS as [$period, $months]) {
                    $p = $cat[$prefix . $period];
                    $row['periods'][] = ['key' => $p['key'], 'period' => $period, 'months' => $months, 'label' => $ctx->t('period_' . $period),
                        'stars' => $p['stars'], 'per_month' => (int) round($p['stars'] / $months), 'save' => Plans::discount($p['stars'], $monthly, $months)];
                }
            }
            $tiers[] = $row;
        }
        $own = $ctx->ownerId();
        $tier = $app->isAdmin($own) ? Plans::ENTERPRISE : $app->tier($own);
        $blocked = $tier === Plans::ENTERPRISE ? 'enterprise' : ($own !== $ctx->userId ? 'helper' : null);
        return ['ok' => true, 'current' => $tier, 'tiers' => $tiers, 'blocked' => $blocked, 'uzs' => CardHandler::enabled($app)];
    }

    /** Stars hisob-fakturasi havolasi (Mini App ichida tg.openInvoice). To'lov webhook'dagi successful_payment orqali yoziladi. */
    private static function invoice(Ctx $ctx, array $body): array
    {
        $app = $ctx->app;
        $plan = Plans::catalog($app->config)[(string) ($body['key'] ?? '')] ?? null;
        if ($plan === null) {
            return [400, ['ok' => false, 'error' => 'bad_input']];
        }
        if ($app->isAdmin($ctx->userId) || $app->tier($ctx->userId) === Plans::ENTERPRISE) {
            return [400, ['ok' => false, 'error' => 'enterprise']];
        }
        if ($ctx->ownerId() !== $ctx->userId) {
            return [403, ['ok' => false, 'error' => 'no_perm']]; // yordamchi egasining tarifini sotib olmaydi
        }
        $r = $app->tg->call('createInvoiceLink', PlansHandler::invoiceParams($app, $ctx->lang, $ctx->userId, $plan));
        if (empty($r['ok']) || !is_string($r['result'] ?? null)) {
            $app->log('createInvoiceLink: ' . ($r['description'] ?? ''));
            return [502, ['ok' => false, 'error' => 'network']];
        }
        return [200, ['ok' => true, 'url' => $r['result']]];
    }

    // ------------------------------------------------------------------ kuzatish: yuborilgan va chiqmagan postlar

    private static function sentOut(Ctx $ctx, array $m): array
    {
        $html = (string) ($m['edited_text'] ?? $m['text'] ?? '');
        return ['id' => (int) $m['id'], 'type' => (string) $m['post_type'], 'text' => $html, 'channel' => (string) ($m['channel_title'] ?? $m['chat_id']),
            'when' => TimeParser::show((string) $m['created_at'], $ctx->tz()), 'edited' => $m['edited_text'] !== null,
            'editable' => $m['post_type'] !== 'poll', 'post_id' => (int) $m['post_id']];
    }

    private static function sentList(Ctx $ctx): array
    {
        return ['ok' => true, 'items' => array_map(static function ($m) use ($ctx) {
            return self::sentOut($ctx, $m);
        }, $ctx->app->messages->listSent($ctx->ownerId(), 30))];
    }

    /** Kanalga chiqib bo'lgan postning matnini tahrirlash (editMessageText/Caption) — botdagi /sent bilan bir xil qoidalar. */
    private static function sentEdit(Ctx $ctx, array $in): array
    {
        $app = $ctx->app;
        if (!$ctx->can('create')) {
            return [403, ['ok' => false, 'error' => 'no_perm']];
        }
        $id = (int) ($in['id'] ?? 0);
        $m = $app->messages->getOwnedSent($ctx->ownerId(), $id);
        if ($m === null) {
            return [404, ['ok' => false, 'error' => 'not_found']];
        }
        $type = (string) $m['post_type'];
        if ($type === 'poll') {
            return [400, ['ok' => false, 'error' => 'poll_text']];
        }
        $html = self::cleanText((string) ($in['text'] ?? ''), $type);
        if (is_array($html)) {
            return [400, ['ok' => false, 'error' => 'too_long', 'len' => $html[1], 'max' => $html[2]]];
        }
        if ($type === 'text' && trim(Html::plain($html)) === '') {
            return [400, ['ok' => false, 'error' => 'empty']];
        }
        $limitType = $type === 'album' ? 'photo' : $type;
        $out = PostRender::watermark($html, $limitType, $app->config->str('bot_username'), $app->isFree($ctx->ownerId()));
        $params = ['chat_id' => (int) $m['chat_id'], 'message_id' => (int) $m['message_id'], 'parse_mode' => 'HTML'];
        if ($type !== 'album') {
            $rows = $app->messageRows($m);
            if ($rows) {
                $params['reply_markup'] = ['inline_keyboard' => $rows];
            }
        }
        $res = $type === 'text' ? $app->tg->call('editMessageText', $params + ['text' => $out]) : $app->tg->call('editMessageCaption', $params + ['caption' => $out]);
        if (empty($res['ok']) && strpos((string) ($res['description'] ?? ''), 'not modified') === false) {
            return [502, ['ok' => false, 'error' => 'edit_fail', 'reason' => $ctx->t(PostRender::reasonKey($res))]];
        }
        $app->messages->setText($id, $html);
        return [200, ['ok' => true]];
    }

    private static function sentDelete(Ctx $ctx, int $id): array
    {
        $app = $ctx->app;
        $m = $ctx->can('delete') ? $app->messages->getOwnedSent($ctx->ownerId(), $id) : null;
        if ($m === null) {
            return [404, ['ok' => false, 'error' => 'not_found']];
        }
        $ids = array_merge([(int) $m['message_id']], array_map('intval', array_filter(explode(',', (string) ($m['extra_ids'] ?? '')))));
        $ok = true;
        foreach ($ids as $mid) {
            $r = $app->tg->call('deleteMessage', ['chat_id' => (int) $m['chat_id'], 'message_id' => $mid]);
            $ok = $ok && (!empty($r['ok']) || strpos(strtolower((string) ($r['description'] ?? '')), 'not found') !== false);
        }
        if (!$ok) {
            return [502, ['ok' => false, 'error' => 'delete_fail']];
        }
        $app->messages->markDeleted($id);
        return [200, ['ok' => true]];
    }

    /** Chiqmagan (xato bilan tugagan) postlar va sabablari. */
    private static function failedList(Ctx $ctx): array
    {
        $rows = $ctx->app->db->all("SELECT p.*, c.title AS channel_title FROM scheduled_posts p LEFT JOIN channels c ON c.channel_id = p.channel_id
             WHERE p.user_id = ? AND p.status = 'failed' ORDER BY p.id DESC LIMIT 20", [$ctx->ownerId()]);
        return ['ok' => true, 'items' => array_map(static function ($p) use ($ctx) {
            $o = self::postOut($ctx, $p);
            $o['error'] = (string) ($p['last_error'] ?? '');
            return $o;
        }, $rows)];
    }

    /** Navbatdagi postni kutmasdan hozir chiqarish (botdagi «🚀 Hozir yuborish» bilan bir xil). */
    private static function postNow(Ctx $ctx, int $id): array
    {
        $app = $ctx->app;
        if (!$ctx->can('send_now')) {
            return [403, ['ok' => false, 'error' => 'no_perm']];
        }
        if (!$app->posts->getOwnedPending($ctx->ownerId(), $id)) {
            return [404, ['ok' => false, 'error' => 'not_found']];
        }
        $app->posts->updatePending($ctx->ownerId(), $id, null, $app->nowSql());
        if (!$app->posts->claim($id)) {
            return [200, ['ok' => true, 'status' => 'queued']];
        }
        $r = (new Scheduler($app))->deliver($app->posts->get($id) ?? []);
        if ($r['status'] === 'sent') {
            return [200, ['ok' => true, 'status' => 'sent']];
        }
        return $r['status'] === 'retry' ? [200, ['ok' => true, 'status' => 'queued']]
            : [200, ['ok' => false, 'status' => 'failed', 'error' => 'send_failed', 'reason' => $ctx->t((string) $r['reason'])]];
    }

    /** Chiqmagan postni qayta navbatga (hozirga) qo'yish. */
    private static function postRetry(Ctx $ctx, int $id): array
    {
        if (!$ctx->can('send_now')) {
            return [403, ['ok' => false, 'error' => 'no_perm']];
        }
        $n = $ctx->app->db->exec("UPDATE scheduled_posts SET status = 'pending', last_error = NULL, attempt_count = 0, scheduled_time = UTC_TIMESTAMP()
             WHERE id = ? AND user_id = ? AND status = 'failed'", [$id, $ctx->ownerId()]);
        return $n > 0 ? [200, ['ok' => true]] : [404, ['ok' => false, 'error' => 'not_found']];
    }

    private static function postOut(Ctx $ctx, array $p): array
    {
        $rec = null;
        if (!empty($p['recurrence_type'])) {
            $rec = PostHandler::repeatLabel($ctx, ['type' => $p['recurrence_type'], 'time' => (int) $p['recurrence_time'],
                'day' => $p['recurrence_day'] !== null ? (int) $p['recurrence_day'] : null]);
        }
        return ['id' => (int) $p['id'], 'type' => (string) $p['post_type'], 'text' => (string) $p['text'],
            'channel' => (string) ($p['channel_title'] ?? $p['channel_id']),
            'when' => TimeParser::show((string) $p['scheduled_time'], $ctx->tz()),
            'when_local' => (new DateTimeImmutable((string) $p['scheduled_time'], new DateTimeZone('UTC')))->setTimezone($ctx->tz())->format('Y-m-d\TH:i'),
            'repeat' => $rec, 'sent_count' => (int) $p['sent_count'], 'button' => $p['button_text'] ? [$p['button_text'], $p['button_url']] : null,
            'reactions' => $p['reactions'], 'delete_after' => $p['delete_after'] !== null ? (int) $p['delete_after'] : null,
            'media_count' => $p['post_type'] === 'album' ? count(PostRender::albumMedia($p)) : ($p['file_id'] ? 1 : 0),
            // to'liq tahrirlash uchun xom qiymatlar
            'file_id' => $p['post_type'] === 'album' ? '' : (string) ($p['file_id'] ?? ''),
            'buttons' => PostRender::buttonList($p),
            'channel_ref' => (int) (($ctx->app->channels->byChannelId((int) $p['channel_id']) ?? [])['id'] ?? 0),
            'options' => PostRender::options($p['options'] ?? null),
            'hidden' => (string) ((PostRender::hidden($p['hidden_text'] ?? null) ?? [])['t'] ?? ''),
            'repeat_key' => empty($p['recurrence_type']) ? '' : ($p['recurrence_type'] === 'interval' ? 'interval' . (int) $p['recurrence_day'] : (string) $p['recurrence_type']),
            'time2' => ($p['recurrence_type'] ?? '') === 'twice' && $p['recurrence_day'] !== null ? Recurrence::clock((int) $p['recurrence_day']) : '',
            'time1' => ($p['recurrence_type'] ?? '') === 'twice' && $p['recurrence_time'] !== null ? Recurrence::clock((int) $p['recurrence_time']) : ''];
    }

    private static function posts(Ctx $ctx): array
    {
        return ['ok' => true, 'posts' => array_map(static function ($p) use ($ctx) {
            return self::postOut($ctx, $p);
        }, $ctx->app->posts->listPending($ctx->ownerId(), 50))];
    }

    /** Mahalliy «YYYY-MM-DDTHH:MM» -> UTC (kelajakda, 1 yil ichida) yoki xato kodi. @return DateTimeImmutable|string */
    private static function parseWhen(Ctx $ctx, string $when)
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/', $when, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || (int) $m[4] > 23 || (int) $m[5] > 59) {
            return 'bad_time';
        }
        $utc = (new DateTimeImmutable('now', $ctx->tz()))->setDate((int) $m[1], (int) $m[2], (int) $m[3])->setTime((int) $m[4], (int) $m[5], 0)
            ->setTimezone(new DateTimeZone('UTC'));
        $diff = $utc->getTimestamp() - $ctx->app->now()->getTimestamp();
        if ($diff < TimeParser::MIN_AHEAD_SEC) {
            return 'past';
        }
        if ($diff > TimeParser::MAX_AHEAD_DAYS * 86400) {
            return 'too_far';
        }
        return $utc;
    }

    /** Mini App muharriridan kelgan HTML: tozalanadi va uzunligi tekshiriladi. @return string|array */
    private static function cleanText(string $html, string $type)
    {
        $clean = Html::sanitize($html);
        $max = PostRender::limitFor($type === 'album' ? 'photo' : $type);
        $len = Html::utf16Len(Html::plain($clean));
        return $len > $max ? ['too_long', $len, $max] : $clean;
    }

    /** @return array{0:int,1:array} */
    private static function create(Ctx $ctx, array $in): array
    {
        $app = $ctx->app;
        if (!$ctx->can('create') || (($in['when'] ?? 'now') === 'now' && !$ctx->can('send_now'))) {
            return [403, ['ok' => false, 'error' => 'no_perm']];
        }
        $channel = $app->channels->getOwned($ctx->ownerId(), (int) ($in['channel_id'] ?? 0));
        if (!$channel) {
            return [400, ['ok' => false, 'error' => 'channel']];
        }
        $draft = self::draftFromInput($ctx, $in);
        if (is_string($draft)) {
            return [400, ['ok' => false, 'error' => $draft]];
        }
        if (isset($draft['error'])) {
            return [400, ['ok' => false] + $draft];
        }
        // asosiy kanal + «Yana kanallar» (faqat egasiniki, takrorsiz)
        $targets = [(int) $channel['id'] => $channel];
        foreach (array_slice((array) ($in['extra_channel_ids'] ?? []), 0, 20) as $eid) {
            $c = is_numeric($eid) ? $app->channels->getOwned($ctx->ownerId(), (int) $eid) : null;
            if ($c !== null) {
                $targets[(int) $c['id']] = $c;
            }
        }
        $limit = $app->queueLimit($ctx->ownerId());
        if ($limit > 0 && $app->posts->pendingCount($ctx->ownerId()) + count($targets) > $limit) {
            return [400, ['ok' => false, 'error' => 'queue_limit', 'max' => $limit]];
        }
        $now = ($in['when'] ?? 'now') === 'now';
        $utc = $now ? $app->now() : self::parseWhen($ctx, (string) $in['when']);
        if (is_string($utc)) {
            return [400, ['ok' => false, 'error' => $utc]];
        }
        $rec = null;
        $repeat = (string) ($in['repeat'] ?? '');
        if ($repeat !== '') {
            $second = isset($in['time2']) && $in['time2'] !== '' ? Recurrence::parseClock((string) $in['time2']) : null;
            $every = null;
            if (preg_match('/^interval(\d+)$/', $repeat, $im)) {
                $every = (int) $im[1];
                $repeat = in_array($every, Recurrence::INTERVALS, true) ? 'interval' : 'bad';
            } elseif ($repeat === 'interval') {
                $repeat = 'bad';
            }
            $rec = $repeat === 'twice' && isset($in['time1']) && $in['time1'] !== ''
                ? self::twiceRule($ctx, (string) $in['time1'], $second) : Recurrence::fromFirst($repeat, $utc, $ctx->tz(), $second, $every);
            if ($rec === null) {
                return [400, ['ok' => false, 'error' => $repeat === 'twice' ? 'twice' : 'repeat']];
            }
            if ($repeat === 'twice' && isset($in['time1']) && $in['time1'] !== '') {
                // ikkala vaqt qo'lda tanlangan: birinchi chiqish — ulardan eng yaqini (sanadan boshlab, agar «keyinroq» tanlangan bo'lsa)
                $from = $now ? $app->now() : max($app->now(), $utc->setTimezone($ctx->tz())->setTime(0, 0, 0)->setTimezone(new DateTimeZone('UTC')));
                $utc = Recurrence::next('twice', (int) $rec['time'], (int) $rec['day'], $from, $ctx->tz()) ?? $utc;
                $now = false;
            }
        }
        $out = [];
        foreach ($targets as $c) {
            $id = $app->posts->create($ctx->ownerId(), (int) $c['channel_id'], $draft, $utc->format('Y-m-d H:i:s'), !$now, $rec, $ctx->userId);
            $res = ['id' => $id, 'channel' => (string) $c['title']];
            if (!$now) {
                $res += ['status' => 'scheduled', 'when' => TimeParser::show($utc->format('Y-m-d H:i:s'), $ctx->tz())];
            } elseif (!$app->posts->claim($id)) {
                $res += ['status' => 'queued'];
            } else {
                $r = (new Scheduler($app))->deliver($app->posts->get($id) ?? []);
                $next = $r['next'] ?? null;
                $res += $r['status'] === 'sent' ? ['status' => 'sent', 'next' => $next ? TimeParser::show($next->format('Y-m-d H:i:s'), $ctx->tz()) : null]
                    : ($r['status'] === 'retry' ? ['status' => 'queued'] : ['status' => 'failed', 'reason' => $ctx->t($r['reason'])]);
            }
            $out[] = $res;
        }
        $reward = $app->afterPostSaved($ctx->ownerId());
        if ($reward !== null) {
            PlansHandler::notifyReward($app, $reward, $ctx->firstName !== '' ? $ctx->firstName : (string) $ctx->userId);
        }
        if (count($out) > 1) {
            return [200, ['ok' => true, 'status' => 'multi', 'results' => $out]];
        }
        $one = $out[0];
        if ($one['status'] === 'failed') {
            return [200, ['ok' => false, 'id' => $one['id'], 'status' => 'failed', 'error' => 'send_failed', 'reason' => $one['reason']]];
        }
        unset($one['channel']);
        return [200, ['ok' => true] + $one];
    }

    /**
     * Albom (2–10 rasm/video): botdagi kabi tugma, reaksiya va yashirin matnsiz.
     * @return array|string
     */
    private static function albumDraft(array $in)
    {
        $media = [];
        foreach (array_slice((array) ($in['media'] ?? []), 0, PostRender::ALBUM_MAX + 1) as $m) {
            $t = is_array($m) ? (string) ($m[0] ?? '') : '';
            $f = is_array($m) ? (string) ($m[1] ?? '') : '';
            if (!in_array($t, ['photo', 'video'], true) || !preg_match('/^[A-Za-z0-9_-]{10,255}$/', $f)) {
                return 'file';
            }
            $media[] = [$t, $f];
        }
        if (count($media) < 2 || count($media) > PostRender::ALBUM_MAX) {
            return 'file';
        }
        $text = self::cleanText((string) ($in['text'] ?? ''), 'album');
        if (is_array($text)) {
            return ['error' => 'too_long', 'len' => $text[1], 'max' => $text[2]];
        }
        $opts = array_values(array_intersect(PostRender::options(is_array($in['options'] ?? null) ? $in['options'] : (string) ($in['options'] ?? '')),
            ['silent', 'pin', 'protect', 'spoiler', 'above']));
        $draft = ['type' => 'album', 'file_id' => null, 'text' => $text, 'media' => $media, 'button_text' => null, 'button_url' => null,
            'reactions' => null, 'delete_after' => null, 'options' => PostRender::optionsString($opts)];
        $ad = (int) ($in['delete_after'] ?? 0);
        if ($ad > 0) {
            if (!in_array($ad, \PostAssist\Keyboards::AUTO_DELETE, true)) {
                return 'delete_after';
            }
            $draft['delete_after'] = $ad;
        }
        return $draft;
    }

    /** @return array|string qoralama yoki xato kodi */
    private static function draftFromInput(Ctx $ctx, array $in)
    {
        $type = (string) ($in['type'] ?? 'text');
        $fileId = (string) ($in['file_id'] ?? '');
        if ($type === 'album') {
            return self::albumDraft($in);
        }
        if (!in_array($type, ['text', 'photo', 'video', 'animation', 'document', 'audio'], true)) {
            return 'type';
        }
        if ($type !== 'text' && !preg_match('/^[A-Za-z0-9_-]{10,255}$/', $fileId)) {
            return 'file';
        }
        $text = self::cleanText((string) ($in['text'] ?? ''), $type);
        if (is_array($text)) {
            return ['error' => 'too_long', 'len' => $text[1], 'max' => $text[2]];
        }
        if ($type === 'text' && trim(Html::plain($text)) === '') {
            return 'empty';
        }
        $draft = ['type' => $type, 'file_id' => $type === 'text' ? null : $fileId, 'text' => $text, 'button_text' => null, 'button_url' => null,
            'reactions' => null, 'delete_after' => null];
        $bt = trim((string) ($in['button_text'] ?? ''));
        $bu = trim((string) ($in['button_url'] ?? ''));
        if ($bt !== '' || $bu !== '') {
            $url = Links::normalize($bu);
            if ($bt === '' || mb_strlen($bt) > 64 || $url === null) {
                return 'button';
            }
            $draft['button_text'] = $bt;
            $draft['button_url'] = $url;
        }
        // bir nechta tugma (qatorlar): bo'lsa birinchisi eski ustunlarga ham yoziladi
        if (isset($in['buttons'])) {
            $rows = Links::cleanButtons($in['buttons']);
            if ($rows === null) {
                return 'button';
            }
            $draft['buttons'] = $rows ?: null;
            $draft['button_text'] = $rows ? $rows[0][0][0] : $draft['button_text'];
            $draft['button_url'] = $rows ? $rows[0][0][1] : $draft['button_url'];
        }
        if (!empty($in['reactions'])) {
            $r = PostRender::parseReactions((string) $in['reactions']);
            if ($r === null) {
                return 'reactions';
            }
            $draft['reactions'] = $r;
        }
        $draft['options'] = PostRender::optionsString(is_array($in['options'] ?? null) ? $in['options'] : (string) ($in['options'] ?? ''));
        $hidden = trim((string) ($in['hidden'] ?? ''));
        if ($hidden !== '') {
            if (mb_strlen($hidden) > PostHandler::HIDDEN_MAX) {
                return 'hidden';
            }
            $draft['hidden'] = PostRender::hiddenJson($ctx->t('hidden_btn_label'), $hidden);
        }
        $ad = (int) ($in['delete_after'] ?? 0);
        if ($ad > 0) {
            if (!in_array($ad, \PostAssist\Keyboards::AUTO_DELETE, true)) {
                return 'delete_after';
            }
            $draft['delete_after'] = $ad;
        }
        return $draft;
    }

    /** @return array{0:int,1:array} */
    private static function update(Ctx $ctx, array $in): array
    {
        if (!$ctx->can('create')) {
            return [403, ['ok' => false, 'error' => 'no_perm']];
        }
        $p = $ctx->app->posts->getOwnedPending($ctx->ownerId(), (int) ($in['id'] ?? 0));
        if (!$p) {
            return [404, ['ok' => false, 'error' => 'not_found']];
        }
        $text = null;
        if (array_key_exists('text', $in) && $p['post_type'] === 'poll') {
            if (trim(Html::plain((string) $in['text'])) !== trim(Html::plain((string) $p['text']))) {
                return [400, ['ok' => false, 'error' => 'poll_text']]; // so'rovnoma savoli botda o'zgartiriladi
            }
        } elseif (array_key_exists('text', $in)) {
            $text = self::cleanText((string) $in['text'], (string) $p['post_type']);
            if (is_array($text)) {
                return [400, ['ok' => false, 'error' => 'too_long', 'len' => $text[1], 'max' => $text[2]]];
            }
            if ($p['post_type'] === 'text' && trim(Html::plain($text)) === '') {
                return [400, ['ok' => false, 'error' => 'empty']];
            }
        }
        $utcSql = null;
        if (!empty($in['when'])) {
            $utc = self::parseWhen($ctx, (string) $in['when']);
            if (is_string($utc)) {
                return [400, ['ok' => false, 'error' => $utc]];
            }
            $utcSql = $utc->format('Y-m-d H:i:s');
        }
        // to'liq tahrirlash: tugma, reaksiya, yashirin matn, sozlamalar, avto-o'chirish, kanal, takror
        $cols = [];
        if (array_key_exists('button_text', $in) || array_key_exists('button_url', $in)) {
            $bt = trim((string) ($in['button_text'] ?? ''));
            $bu = trim((string) ($in['button_url'] ?? ''));
            if ($bt === '' && $bu === '') {
                $cols['button_text'] = null;
                $cols['button_url'] = null;
            } else {
                $url = Links::normalize($bu);
                if ($bt === '' || mb_strlen($bt) > 64 || $url === null) {
                    return [400, ['ok' => false, 'error' => 'button']];
                }
                $cols['button_text'] = $bt;
                $cols['button_url'] = $url;
            }
        }
        if (isset($in['buttons']) && $p['post_type'] !== 'album' && $p['post_type'] !== 'poll') {
            $rows = Links::cleanButtons($in['buttons']);
            if ($rows === null) {
                return [400, ['ok' => false, 'error' => 'button']];
            }
            $cols['buttons'] = PostRender::buttonsJson($rows);
            $cols['button_text'] = $rows ? $rows[0][0][0] : null;
            $cols['button_url'] = $rows ? $rows[0][0][1] : null;
        }
        if (array_key_exists('reactions', $in)) {
            if ((string) $in['reactions'] === '') {
                $cols['reactions'] = null;
            } else {
                $r = PostRender::parseReactions((string) $in['reactions']);
                if ($r === null) {
                    return [400, ['ok' => false, 'error' => 'reactions']];
                }
                $cols['reactions'] = $r;
            }
        }
        if (array_key_exists('options', $in)) {
            $cols['options'] = PostRender::optionsString(is_array($in['options']) ? $in['options'] : (string) $in['options']);
        }
        if (array_key_exists('hidden', $in) && $p['post_type'] !== 'album') {
            $hidden = trim((string) $in['hidden']);
            if ($hidden === '') {
                $cols['hidden_text'] = null;
            } elseif (mb_strlen($hidden) > PostHandler::HIDDEN_MAX) {
                return [400, ['ok' => false, 'error' => 'hidden']];
            } else {
                $cols['hidden_text'] = PostRender::hiddenJson($ctx->t('hidden_btn_label'), $hidden);
            }
        }
        if (array_key_exists('delete_after', $in)) {
            $ad = (int) $in['delete_after'];
            if ($ad > 0 && !in_array($ad, \PostAssist\Keyboards::AUTO_DELETE, true)) {
                return [400, ['ok' => false, 'error' => 'delete_after']];
            }
            $cols['delete_after'] = $ad > 0 ? $ad : null;
        }
        if (!empty($in['channel_id'])) {
            $c = $ctx->app->channels->getOwned($ctx->ownerId(), (int) $in['channel_id']);
            if (!$c) {
                return [400, ['ok' => false, 'error' => 'channel']];
            }
            $cols['channel_id'] = (int) $c['channel_id'];
        }
        if (array_key_exists('repeat', $in)) {
            $repeat = (string) $in['repeat'];
            if ($repeat === '') {
                $cols += ['recurrence_type' => null, 'recurrence_time' => null, 'recurrence_day' => null];
            } else {
                $base = $utcSql !== null ? new DateTimeImmutable($utcSql, new DateTimeZone('UTC')) : new DateTimeImmutable((string) $p['scheduled_time'], new DateTimeZone('UTC'));
                $second = isset($in['time2']) && $in['time2'] !== '' ? Recurrence::parseClock((string) $in['time2']) : null;
                $every = null;
                if (preg_match('/^interval(\d+)$/', $repeat, $im)) {
                    $every = (int) $im[1];
                    $repeat = in_array($every, Recurrence::INTERVALS, true) ? 'interval' : 'bad';
                }
                $twice1 = $repeat === 'twice' && isset($in['time1']) && $in['time1'] !== '';
                $rec = $twice1 ? self::twiceRule($ctx, (string) $in['time1'], $second) : Recurrence::fromFirst($repeat, $base, $ctx->tz(), $second, $every);
                if ($rec === null) {
                    return [400, ['ok' => false, 'error' => $repeat === 'twice' ? 'twice' : 'repeat']];
                }
                $cols += ['recurrence_type' => $rec['type'], 'recurrence_time' => $rec['time'], 'recurrence_day' => $rec['day']];
                if ($twice1) {
                    $nx = Recurrence::next('twice', (int) $rec['time'], (int) $rec['day'], max($ctx->app->now(), $base->setTimezone($ctx->tz())->setTime(0, 0, 0)->setTimezone(new DateTimeZone('UTC'))), $ctx->tz());
                    if ($nx !== null) {
                        $utcSql = $nx->format('Y-m-d H:i:s');
                    }
                }
            }
        }
        $ctx->app->posts->updatePending($ctx->ownerId(), (int) $p['id'], $text, $utcSql);
        if ($cols) {
            $ctx->app->posts->updateFields($ctx->ownerId(), (int) $p['id'], $cols);
        }
        return [200, ['ok' => true, 'post' => self::postOut($ctx, $ctx->app->posts->getOwnedPending($ctx->ownerId(), (int) $p['id']) ?? $p)]];
    }

    /** @return array{0:int,1:array} */
    private static function settings(Ctx $ctx, array $in): array
    {
        if (isset($in['lang'])) {
            if (!in_array($in['lang'], I18n::LANGS, true)) {
                return [400, ['ok' => false, 'error' => 'lang']];
            }
            $new = (string) $in['lang'];
            $changed = $new !== $ctx->lang;
            $ctx->app->users->setLang($ctx->userId, $new);
            if ($changed) {
                // botdagi pastki menyu ham yangi tilga o'tsin (aks holda eski tilda qolib ketadi)
                $ctx->lang = $new;
                $ctx->replyMenu($ctx->t('lang_set'));
                \PostAssist\Services\BotCommands::applyForChat($ctx->app, $ctx->userId, $new);
            }
        }
        // telefon vaqt mintaqasi (Intl): FAQAT foydalanuvchi o'zi tanlamagan bo'lsa saqlanadi — qo'lda tanlov ustidan yozilmaydi
        if (isset($in['timezone_auto']) && !$ctx->app->tzChosen($ctx->userId)) {
            $auto = (string) $in['timezone_auto'];
            if (in_array($auto, \DateTimeZone::listIdentifiers(), true)) {
                $ctx->app->users->setTimezone($ctx->userId, $auto);
                $ctx->app->forgetTz($ctx->userId);
            }
        }
        if (isset($in['timezone'])) {
            $tz = SettingsHandler::resolveTimezone((string) $in['timezone']);
            if ($tz === null) {
                return [400, ['ok' => false, 'error' => 'timezone']];
            }
            $ctx->app->users->setTimezone($ctx->userId, $tz);
            $ctx->app->forgetTz($ctx->userId);
        }
        return [200, ['ok' => true]];
    }

    /** «Kuniga 2 marta»: ikkala vaqt qo'lda (HH:MM). Ikkalasi to'g'ri va har xil bo'lmasa — null. */
    private static function twiceRule(Ctx $ctx, string $time1, ?int $second): ?array
    {
        $first = Recurrence::parseClock($time1);
        if ($first === null || $second === null || $first === $second) {
            return null;
        }
        return ['type' => 'twice', 'time' => min($first, $second), 'day' => max($first, $second)];
    }

    /** AI: {mode: post, topic, style} yoki {mode: edit, text, action}. @return array{0:int,1:array} */
    private static function ai(Ctx $ctx, array $in): array
    {
        $app = $ctx->app;
        if (!$app->ai->enabled()) {
            return [400, ['ok' => false, 'error' => 'ai_disabled']];
        }
        if (!$ctx->can('ai')) {
            return [403, ['ok' => false, 'error' => 'no_perm']];
        }
        $mode = (string) ($in['mode'] ?? '');
        if ($mode === 'post') {
            $topic = trim((string) ($in['topic'] ?? ''));
            $style = (string) ($in['style'] ?? 'news');
            if (mb_strlen($topic) < AiHandler::TOPIC_MIN || mb_strlen($topic) > AiHandler::TOPIC_MAX || !in_array($style, Ai::STYLES, true)) {
                return [400, ['ok' => false, 'error' => 'bad_input']];
            }
            $max = PostRender::TEXT_LIMIT - 200;
            $system = Ai::system($ctx->lang, $max);
            $prompt = Ai::postPrompt($topic, $style);
        } elseif ($mode === 'edit') {
            $text = (string) ($in['text'] ?? '');
            $action = (string) ($in['action'] ?? '');
            $max = (int) ($in['max'] ?? PostRender::TEXT_LIMIT) === PostRender::CAPTION_LIMIT ? PostRender::CAPTION_LIMIT - 40 : PostRender::TEXT_LIMIT - 40;
            if (trim(Html::plain(Html::sanitize($text))) === '' || !in_array($action, Ai::EDITS, true)) {
                return [400, ['ok' => false, 'error' => 'bad_input']];
            }
            $system = Ai::system(Ai::editLang($action, $ctx->lang), $max);
            $prompt = Ai::editPrompt(Html::sanitize($text), $action);
        } else {
            return [400, ['ok' => false, 'error' => 'bad_input']];
        }
        $day = $app->today();
        $src = $app->aiUsage->reserve($ctx->ownerId(), $app->aiLimit($ctx->ownerId()), $day, $app->nowSql(), $app->aiPerMinute($ctx->ownerId()));
        if ($src === 'rate') {
            return [429, ['ok' => false, 'error' => 'ai_rate', 'n' => $app->aiPerMinute($ctx->ownerId()), 's' => $app->aiUsage->rateWait($ctx->ownerId(), $app->nowSql())]];
        }
        if ($src === null) {
            return [429, ['ok' => false, 'error' => 'ai_limit']];
        }
        @set_time_limit(120);
        $res = $app->ai->generate($system, $prompt, $max);
        if (!$res['ok']) {
            $app->aiUsage->refund($ctx->ownerId(), $src, $day, $app->nowSql());
            return [502, ['ok' => false, 'error' => 'ai_failed']];
        }
        return [200, ['ok' => true, 'text' => $res['text']]];
    }

    /**
     * Rasm/video yuklash: fayl botning foydalanuvchi bilan chatiga yuboriladi (Telegram file_id olish uchun) va darhol o'chiriladi.
     * @return array{0:int,1:array}
     */
    /** @param bool $any bot ekranlari uchun: GIF va boshqa fayllar ham (hujjat sifatida) */
    private static function upload(Ctx $ctx, ?array $file, bool $any = false): array
    {
        // api.php faqat is_uploaded_file() dan o'tgan faylni beradi
        if ($file === null || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_file((string) ($file['tmp_name'] ?? ''))) {
            return [400, ['ok' => false, 'error' => 'upload']];
        }
        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > self::UPLOAD_MAX) {
            return [400, ['ok' => false, 'error' => 'too_big', 'max_mb' => intdiv(self::UPLOAD_MAX, 1048576)]];
        }
        $path = (string) $file['tmp_name'];
        $mime = self::sniff($path);
        $name = 'upload';
        if ($mime === null && $any) {
            $head = (string) @file_get_contents($path, false, null, 0, 6);
            $mime = strncmp($head, 'GIF8', 4) === 0 ? 'image/gif' : 'application/octet-stream';
            $clean = (string) preg_replace('/[^\p{L}\p{N} ._()-]+/u', '', (string) ($file['name'] ?? ''));
            $name = $clean !== '' ? mb_substr($clean, 0, 60) : 'file';
        }
        if ($mime === null) {
            return [400, ['ok' => false, 'error' => 'file_type']];
        }
        $kind = strpos($mime, 'video/') === 0 ? 'video' : ($mime === 'image/gif' ? 'animation' : ($mime === 'application/octet-stream' ? 'document' : 'photo'));
        $method = ['video' => 'sendVideo', 'animation' => 'sendAnimation', 'document' => 'sendDocument', 'photo' => 'sendPhoto'][$kind];
        $res = $ctx->app->tg->call($method, ['chat_id' => $ctx->userId, $kind => new \CURLFile($path, $mime, $name), 'disable_notification' => true]);
        if (empty($res['ok'])) {
            return [502, ['ok' => false, 'error' => 'telegram']];
        }
        $msg = $res['result'];
        if ($kind === 'photo') {
            $fid = (string) (is_array($msg['photo'] ?? null) ? (end($msg['photo'])['file_id'] ?? '') : '');
        } else {
            // Telegram GIF'ni ba'zan document sifatida qaytaradi
            $fid = (string) ($msg[$kind]['file_id'] ?? ($msg['document']['file_id'] ?? ''));
        }
        if (!empty($msg['message_id'])) {
            $ctx->app->tg->call('deleteMessage', ['chat_id' => $ctx->userId, 'message_id' => (int) $msg['message_id']]);
        }
        return $fid !== '' ? [200, ['ok' => true, 'type' => $kind, 'file_id' => $fid]] : [502, ['ok' => false, 'error' => 'telegram']];
    }

    /** Fayl turini baytlardan aniqlash (kengaytmaga ishonilmaydi). */
    public static function sniff(string $path): ?string
    {
        $h = (string) @file_get_contents($path, false, null, 0, 16);
        if (strncmp($h, "\xFF\xD8\xFF", 3) === 0) {
            return 'image/jpeg';
        }
        if (strncmp($h, "\x89PNG\r\n\x1a\n", 8) === 0) {
            return 'image/png';
        }
        if (strncmp($h, 'RIFF', 4) === 0 && substr($h, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        if (substr($h, 4, 4) === 'ftyp') {
            return 'video/mp4';
        }
        return null;
    }

    /** Botdagi tayyor qoralama (preview bosqichida) — Mini App'da davom ettirish uchun. */
    private static function draft(Ctx $ctx): array
    {
        $st = $ctx->state();
        $d = $st['data']['draft'] ?? null;
        if ($st === null || !is_array($d) || strpos($st['state'], 'post_') !== 0 || ($d['type'] ?? '') === 'album') {
            return ['ok' => true, 'draft' => null];
        }
        return ['ok' => true, 'draft' => ['type' => $d['type'], 'file_id' => $d['file_id'], 'text' => (string) $d['text'],
            'button_text' => $d['button_text'] ?? null, 'button_url' => $d['button_url'] ?? null, 'reactions' => $d['reactions'] ?? null,
            'delete_after' => $d['delete_after'] ?? null, 'channel_id' => (int) ($st['data']['channel'] ?? 0)]];
    }

    // ------------------------------------------------------------------ 💰 birja (katalog, e'lon, suhbat; e'lon qo'yish — botda)

    private static function listingOut(Ctx $ctx, array $l): array
    {
        return ['id' => (int) $l['id'], 'title' => (string) ($l['title'] ?? ''), 'username' => (string) $l['username'],
            'subscribers' => (int) $l['subscribers'], 'price' => MarketHandler::price($l), 'category' => (string) $l['category'],
            'category_name' => I18n::t('mkc_' . $l['category'], $ctx->lang), 'description' => (string) ($l['description'] ?? ''),
            'country' => (string) ($l['country'] ?? '') !== '' ? (string) $l['country'] : \PostAssist\Services\Region::GLOBAL,
            'region' => \PostAssist\Services\Region::label((string) ($l['country'] ?? ''), $ctx->lang), 'flag' => MarketHandler::flagOf($l),
            'mine' => (int) $l['owner_id'] === $ctx->userId];
    }

    private static function market(Ctx $ctx, array $in): array
    {
        $app = $ctx->app;
        $cat = isset($in['cat']) && in_array($in['cat'], \PostAssist\Repo\Market::CATEGORIES, true) ? (string) $in['cat'] : null;
        $page = max(0, min(500, (int) ($in['page'] ?? 0)));
        $myCountry = $app->userCountry($ctx->userId);
        $only = strtoupper((string) ($in['country'] ?? ''));
        $only = $only !== '' && \PostAssist\Services\Region::valid($only) ? $only : null; // bo'sh — hammasi (o'z davlati birinchi)
        $q = mb_substr(trim((string) ($in['q'] ?? '')), 0, 64);
        $res = $app->market->catalog($cat, $page, $myCountry, $only, $q);
        $countries = [];
        foreach ($app->market->countries() as $code => $n) {
            $countries[] = ['code' => $code, 'label' => \PostAssist\Services\Region::label($code, $ctx->lang), 'n' => $n, 'mine' => $code === $myCountry];
        }
        usort($countries, static function ($a, $b) {
            return ($b['mine'] <=> $a['mine']) ?: ($b['n'] <=> $a['n']);
        });
        $cats = [];
        foreach (\PostAssist\Repo\Market::CATEGORIES as $c) {
            $cats[] = ['key' => $c, 'name' => I18n::t('mkc_' . $c, $ctx->lang)];
        }
        return ['ok' => true, 'items' => array_map(static function ($l) use ($ctx) {
            return self::listingOut($ctx, $l);
        }, $res['rows']), 'total' => $res['total'], 'page' => $page, 'pages' => (int) ceil($res['total'] / \PostAssist\Repo\Market::PAGE),
            'categories' => $cats, 'cat' => $cat, 'banned' => $app->market->isBanned($ctx->userId),
            'my_country' => $myCountry, 'my_region' => \PostAssist\Services\Region::label($myCountry, $ctx->lang), 'countries' => $countries, 'country' => $only, 'q' => $q,
            'mine' => array_map(static function ($l) use ($ctx) {
                return self::listingOut($ctx, $l) + ['status' => (string) $l['status']];
            }, $app->market->mine($ctx->userId))];
    }

    private static function marketView(Ctx $ctx, int $id): array
    {
        $l = $ctx->app->market->get($id);
        if (!$l || ($l['status'] !== 'active' && (int) $l['owner_id'] !== $ctx->userId)) {
            return [404, ['ok' => false, 'error' => 'not_found']];
        }
        $t = $ctx->app->market->threadFor($id, $ctx->userId);
        return [200, ['ok' => true, 'listing' => self::listingOut($ctx, $l), 'thread' => $t ? (int) $t['id'] : null]];
    }

    private static function marketThreads(Ctx $ctx): array
    {
        $uid = $ctx->userId;
        return ['ok' => true, 'threads' => array_map(static function ($t) use ($uid, $ctx) {
            return ['id' => (int) $t['id'], 'title' => (string) ($t['title'] ?? ''), 'username' => (string) $t['username'],
                'role' => (int) $t['owner_id'] === $uid ? 'owner' : 'buyer', 'messages' => (int) $t['messages'],
                'blocked' => $t['status'] === 'blocked', 'last' => TimeParser::show((string) $t['last_at'], $ctx->tz())];
        }, $ctx->app->market->threadsOf($uid, 30))];
    }

    /** Suhbat xabarlari — faqat ishtirokchi ko'radi (IDOR). */
    private static function marketThread(Ctx $ctx, int $id): array
    {
        $t = $ctx->app->market->thread($id);
        if (!$t || ((int) $t['buyer_id'] !== $ctx->userId && (int) $t['owner_id'] !== $ctx->userId)) {
            return [404, ['ok' => false, 'error' => 'not_found']];
        }
        $uid = $ctx->userId;
        return [200, ['ok' => true, 'thread' => ['id' => (int) $t['id'], 'title' => (string) ($t['title'] ?? ''), 'username' => (string) $t['username'],
            'blocked' => $t['status'] === 'blocked', 'role' => (int) $t['owner_id'] === $uid ? 'owner' : 'buyer'],
            'messages' => array_map(static function ($m) use ($uid, $ctx) {
                return ['me' => (int) $m['sender_id'] === $uid, 'text' => (string) $m['body'], 'at' => TimeParser::show((string) $m['created_at'], $ctx->tz())];
            }, $ctx->app->market->messages($id, 40))]];
    }

    /** Yangi so'rov (listing) yoki suhbatga javob (thread) — bot bilan bir xil himoya (MarketHandler::send). */
    private static function marketSend(Ctx $ctx, array $in): array
    {
        $target = !empty($in['thread']) ? ['thread' => (int) $in['thread']] : ['listing' => (int) ($in['listing'] ?? 0)];
        $r = MarketHandler::send($ctx->app, $ctx->userId, $target, (string) ($in['text'] ?? ''));
        if ($r['code'] === 'ok') {
            return [200, ['ok' => true, 'thread' => $r['thread']]];
        }
        $key = [
            'len' => ['mk_msg_len', ['min' => MarketHandler::MSG_MIN, 'max' => MarketHandler::MSG_MAX]],
            'not_found' => ['mk_not_found', []], 'blocked' => ['mk_thread_blocked', []], 'banned' => ['mk_banned', []],
            'limit' => ['mk_limit', ['n' => \PostAssist\Repo\Market::REQUESTS_PER_DAY]],
            'full' => ['mk_msg_full', ['n' => \PostAssist\Repo\Market::MAX_MESSAGES]], 'dup' => ['mk_msg_dup', []],
            'unsafe' => ['mk_blocked_' . ($r['reason'] ?? 'link'), []],
        ][$r['code']] ?? ['mk_not_found', []];
        return [$r['code'] === 'not_found' ? 404 : 400, ['ok' => false, 'error' => $r['code'], 'message' => strip_tags(I18n::t($key[0], $ctx->lang, $key[1]))]];
    }

    // ------------------------------------------------------------------ 📝 shablonlar

    private static function templates(Ctx $ctx): array
    {
        $out = [];
        foreach ($ctx->app->templates->listFor($ctx->ownerId()) as $t) {
            $d = json_decode((string) $t['draft'], true);
            if (is_array($d) && ($d['type'] ?? '') !== 'album') { // albom Mini App muharririda yo'q
                $out[] = ['id' => (int) $t['id'], 'name' => (string) $t['name'], 'type' => (string) $d['type']];
            }
        }
        return ['ok' => true, 'templates' => $out, 'max' => $ctx->app->templateLimit($ctx->ownerId())];
    }

    private static function template(Ctx $ctx, int $id): array
    {
        $t = $ctx->app->templates->getOwned($ctx->ownerId(), $id);
        if ($t === null || ($t['draft']['type'] ?? '') === 'album') {
            return [404, ['ok' => false, 'error' => 'not_found']];
        }
        $d = $t['draft'];
        $h = PostRender::hidden($d['hidden'] ?? null);
        $ctx->app->templates->touch($id);
        return [200, ['ok' => true, 'template' => ['type' => (string) $d['type'], 'file_id' => (string) ($d['file_id'] ?? ''), 'text' => (string) ($d['text'] ?? ''),
            'button_text' => (string) ($d['button_text'] ?? ''), 'button_url' => (string) ($d['button_url'] ?? ''), 'reactions' => (string) ($d['reactions'] ?? ''),
            'delete_after' => (int) ($d['delete_after'] ?? 0), 'options' => PostRender::options($d['options'] ?? null), 'hidden' => $h['t'] ?? '', 'buttons' => PostRender::buttonList($d)]]];
    }

    private static function templateSave(Ctx $ctx, array $in): array
    {
        $app = $ctx->app;
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['name'] ?? '')));
        if ($name === '' || mb_strlen($name) > TemplateHandler::NAME_MAX) {
            return [400, ['ok' => false, 'error' => 'name']];
        }
        $limit = $app->templateLimit($ctx->ownerId());
        if ($app->templates->countFor($ctx->ownerId()) >= $limit) {
            return [400, ['ok' => false, 'error' => 'tpl_limit', 'max' => $limit]];
        }
        if ((string) ($in['type'] ?? '') === 'album') {
            return [400, ['ok' => false, 'error' => 'type']]; // albom shablonga saqlanmaydi
        }
        $draft = self::draftFromInput($ctx, $in);
        if (is_string($draft)) {
            return [400, ['ok' => false, 'error' => $draft]];
        }
        if (isset($draft['error'])) {
            return [400, ['ok' => false] + $draft];
        }
        return [200, ['ok' => true, 'id' => $app->templates->create($ctx->ownerId(), $name, $draft, $app->now())]];
    }

    /** 📊 Kanal statistikasi (bot bilan bir xil manba: StatsHandler::channelStats). */
    private static function stats(Ctx $ctx): array
    {
        return ['ok' => true, 'channels' => StatsHandler::channelStats($ctx->app, $ctx->ownerId()),
            'top' => StatsHandler::topPosts($ctx->app, $ctx->ownerId(), $ctx->tz(), 30, 5), 'best' => StatsHandler::bestTime($ctx->app, $ctx->ownerId(), $ctx->tz())];
    }

    // ------------------------------------------------------------------ 💬 izohlar (egasi uchun)

    private static function comments(Ctx $ctx): array
    {
        $own = $ctx->ownerId();
        return ['ok' => true, 'comments' => array_map(static function ($c) use ($ctx, $own) {
            $snip = trim(Html::plain((string) $c['post_text']));
            return ['id' => (int) $c['id'], 'post_id' => (int) $c['post_id'], 'post' => mb_substr($snip !== '' ? $snip : '[' . $c['post_type'] . ']', 0, 60),
                'name' => (string) $c['name'], 'text' => (string) $c['text'], 'mine' => (int) $c['user_id'] === $own,
                'at' => TimeParser::show((string) $c['created_at'], $ctx->tz())];
        }, $ctx->app->comments->recentForOwner($own, 60))];
    }

    /** Egasi o'z postiga javob yozadi (havola mumkin). */
    private static function commentReply(Ctx $ctx, array $in): array
    {
        $app = $ctx->app;
        $p = $app->posts->get((int) ($in['post_id'] ?? 0));
        if (!$p || (int) $p['user_id'] !== $ctx->ownerId() || !in_array('comments', PostRender::options($p['options'] ?? null), true) || !$ctx->can('create')) {
            return [404, ['ok' => false, 'error' => 'not_found']];
        }
        $text = trim((string) ($in['text'] ?? ''));
        if (mb_strlen($text) < CommentsHandler::MIN || mb_strlen($text) > CommentsHandler::MAX) {
            return [400, ['ok' => false, 'error' => 'comment_len']];
        }
        $app->comments->add((int) $p['id'], $ctx->ownerId(), $ctx->userId, $ctx->firstName !== '' ? $ctx->firstName : 'Admin', $text, $app->now());
        CommentsHandler::refreshButtons($app, (int) $p['id']);
        return [200, ['ok' => true]];
    }

    /** 🌍 Davlat/shahar bo'yicha vaqt mintaqasi qidiruvi (bot bilan bir xil manba). */
    private static function tzSearch(Ctx $ctx, string $q): array
    {
        $q = mb_substr(trim($q), 0, 60);
        $out = [];
        $z = \PostAssist\Services\Countries::zoneFor($q);
        if ($z !== null) {
            $out[] = ['zone' => $z, 'label' => \PostAssist\Services\Countries::zoneLabel($z, $ctx->app->now()), 'country' => '', 'flag' => '🕒'];
        }
        foreach (\PostAssist\Services\Countries::search($q, 6) as $code) {
            foreach (array_slice(\PostAssist\Services\Countries::distinctZones($code, $ctx->app->now()), 0, 12) as $zone) {
                $out[] = ['zone' => $zone, 'label' => \PostAssist\Services\Countries::zoneLabel($zone, $ctx->app->now()),
                    'country' => \PostAssist\Services\Countries::name($code, $ctx->lang), 'flag' => \PostAssist\Services\Countries::flag($code)];
            }
        }
        return ['ok' => true, 'results' => array_slice($out, 0, 40)];
    }
}
