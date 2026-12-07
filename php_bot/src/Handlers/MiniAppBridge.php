<?php
declare(strict_types=1);

namespace PostAssist\Handlers;

use PostAssist\App;
use PostAssist\I18n;
use PostAssist\Router;
use PostAssist\Telegram;

/**
 * 🌉 Mini App ↔ bot ko'prigi: botdagi HAR BIR ekran (autopilot, kontent-reja, RSS, shablonlar, ko'p post, so'rovnoma, jamoa,
 * taklif, promo, hisobot, kanallar…) Mini App ichida ham ishlaydi — bot mantiqi bitta, ikki marta yozilmaydi.
 * Tugma bosilishi (`d`) yoki matn (`t`) odatdagi yangilanish sifatida Router'dan o'tkaziladi; foydalanuvchi chatiga ketadigan
 * xabarlar yuborilmaydi — ushlanib, Mini App'ga ekran sifatida qaytariladi. Kanalga yuborish, getChat va hokazo — haqiqiy.
 */
final class MiniAppBridge
{
    /** Bu bosqichlarda bot foydalanuvchi xabarini nusxalaydi (copyMessage) — faqat bot chatida ishlaydi. */
    private const BOT_ONLY_STATES = ['bc_wait'];

    /**
     * Mini App yuklagan fayl (upload javobi) -> Telegram xabar maydonlari.
     * @return array|null|false null — media yo'q; false — noto'g'ri
     */
    private static function mediaFrom($m)
    {
        if ($m === null) {
            return null;
        }
        if (!is_array($m)) {
            return false;
        }
        $type = (string) ($m['type'] ?? '');
        $fid = (string) ($m['file_id'] ?? '');
        if (!in_array($type, ['photo', 'video', 'animation', 'document'], true) || !preg_match('/^[A-Za-z0-9_-]{10,255}$/', $fid)) {
            return false;
        }
        $base = ['file_id' => $fid, 'file_unique_id' => substr(md5($fid), 0, 16)];
        if ($type === 'photo') {
            return ['photo' => [$base + ['width' => 1280, 'height' => 1280]]];
        }
        if ($type === 'video') {
            return ['video' => $base + ['width' => 1280, 'height' => 720, 'duration' => 0]];
        }
        $name = mb_substr((string) preg_replace('/[^\p{L}\p{N} ._()-]+/u', '', (string) ($m['name'] ?? '')), 0, 60);
        $doc = $base + ['file_name' => $name !== '' ? $name : 'file'];
        return $type === 'animation' ? ['animation' => $base + ['width' => 480, 'height' => 480, 'duration' => 0], 'document' => $doc] : ['document' => $doc];
    }

    /** @return array{0:int,1:array} */
    public static function run(App $app, array $user, array $in): array
    {
        $uid = (int) $user['id'];
        $data = isset($in['d']) ? (string) $in['d'] : null;
        $text = isset($in['t']) ? (string) $in['t'] : null;
        $media = self::mediaFrom($in['m'] ?? null);
        if ($media === false || ($media === null && ($data === null || $data === '' || strlen($data) > 64) && ($text === null || trim($text) === '' || strlen($text) > 6000))) {
            return [400, ['ok' => false, 'error' => 'bad_input']];
        }
        if ($media !== null && $text !== null && mb_strlen($text) > 1024) {
            return [400, ['ok' => false, 'error' => 'too_long', 'len' => mb_strlen($text), 'max' => 1024]];
        }
        // haqiqiy xabar kerak bo'lgan bosqichlar (copyMessage): Mini App'dan emas, bot chatidan
        $cur = $app->states->get($uid);
        if (($data === null || $data === '') && $cur !== null && in_array($cur['state'], self::BOT_ONLY_STATES, true)) {
            return [200, ['ok' => true, 'screens' => [['text' => I18n::t('ma_br_bot_only', I18n::norm((string) (($app->users->get($uid) ?? [])['lang'] ?? 'uz'))), 'rows' => [], 'edit' => false]],
                'menu' => false, 'bot_link' => true, 'bot_kind' => 'bot', 'state' => $cur['state']]];
        }
        $from = ['id' => $uid, 'is_bot' => false, 'first_name' => (string) ($user['first_name'] ?? ''), 'last_name' => (string) ($user['last_name'] ?? ''),
            'username' => (string) ($user['username'] ?? ''), 'language_code' => (string) ($user['language_code'] ?? ''), 'is_premium' => !empty($user['is_premium'])];
        $chat = ['id' => $uid, 'type' => 'private'];
        if ($data !== null && $data !== '') {
            $update = ['update_id' => 0, 'callback_query' => ['id' => 'mini', 'from' => $from, 'data' => $data,
                'message' => ['message_id' => 1, 'chat' => $chat, 'text' => 'x']]];
        } elseif ($media !== null) {
            // Mini App'da yuklangan rasm/video/GIF/fayl — botga oddiy media xabar kabi (izoh = caption)
            $msg = ['message_id' => 1, 'from' => $from, 'chat' => $chat, 'date' => time()] + $media;
            if ($text !== null && trim($text) !== '') {
                $msg['caption'] = $text;
            }
            $update = ['update_id' => 0, 'message' => $msg];
        } else {
            $update = ['update_id' => 0, 'message' => ['message_id' => 1, 'from' => $from, 'chat' => $chat, 'date' => time(), 'text' => (string) $text]];
        }

        // «◀️ Orqaga» va «🏠 Menyu» faqat botda: Mini App'da tepada Telegram «orqaga» tugmasi, pastda bosh sahifa bor
        $nav = [];
        foreach (I18n::LANGS as $l) {
            $nav[I18n::bare(I18n::t('btn_back', $l))] = true;
            $nav[I18n::bare(I18n::t('btn_home', $l))] = true;
        }
        $screens = [];
        $menu = false;
        $botLink = false;
        $botKind = null; // 'contact' (telefon) yoki 'invoice' (Stars to'lovi) — faqat bot chatida ishlaydi
        $real = $app->tg;
        $transport = static function (string $method, array $p) use (&$screens, &$menu, &$botLink, &$botKind, $real, $uid, $nav): array {
            $private = isset($p['chat_id']) && (int) $p['chat_id'] === $uid;
            if ($method === 'answerCallbackQuery') {
                return ['ok' => true, 'result' => true];
            }
            if (!$private) {
                return $real->call($method, $p); // kanal, getChat, getChatMember, deleteMessage (kanalda) … — haqiqiy
            }
            if (in_array($method, ['sendMessage', 'editMessageText', 'sendPhoto', 'sendVideo', 'sendDocument', 'sendAnimation', 'sendAudio', 'copyMessage', 'sendInvoice'], true)) {
                $kb = $p['reply_markup'] ?? null;
                $kb = is_string($kb) ? json_decode($kb, true) : $kb;
                $rows = [];
                if (is_array($kb) && isset($kb['inline_keyboard'])) {
                    foreach ($kb['inline_keyboard'] as $row) {
                        $r = [];
                        foreach ((array) $row as $b) {
                            if (!isset($b['text'])) {
                                continue;
                            }
                            if (($b['callback_data'] ?? '') === 'm:home' || isset($nav[I18n::bare((string) $b['text'])])) {
                                continue;
                            }
                            $item = ['t' => (string) $b['text']];
                            if (isset($b['callback_data'])) {
                                $item['d'] = (string) $b['callback_data'];
                            } elseif (isset($b['url'])) {
                                $item['u'] = (string) $b['url'];
                            } elseif (isset($b['web_app'])) {
                                continue; // Mini App ichida web_app tugmasi kerak emas
                            } else {
                                continue;
                            }
                            $r[] = $item;
                        }
                        if ($r) {
                            $rows[] = $r;
                        }
                    }
                } elseif (is_array($kb) && isset($kb['keyboard'])) {
                    if (strpos(json_encode($kb), 'request_contact') !== false) {
                        $botLink = true; // kontakt so'rash faqat bot chatida ishlaydi
                        $botKind = 'contact';
                        // tugma bot chatida haqiqatan tursin: «Botda davom etish» bosilganda foydalanuvchi uni darhol ko'radi
                        $real->call($method, $p);
                    } else {
                        $menu = true; // bosh menyu klaviaturasi = oqim tugadi
                    }
                }
                $txt = (string) ($p['text'] ?? $p['caption'] ?? '');
                if ($method === 'sendInvoice') {
                    $botLink = true;
                    $botKind = 'invoice';
                    $txt = (string) ($p['title'] ?? '');
                    $real->call($method, $p); // to'lov oynasi bot chatida kutib turadi
                }
                if ($txt !== '' || $rows) {
                    $screens[] = ['text' => $txt, 'rows' => $rows, 'edit' => $method === 'editMessageText'];
                }
            }
            return ['ok' => true, 'result' => ['message_id' => 1]];
        };

        $app->tg = new Telegram('x', 'https://x', $transport);
        $app->bridgeMode = true;
        try {
            (new Router($app))->handle($update);
        } catch (\Throwable $e) {
            $app->bridgeMode = false;
            $app->tg = $real;
            $app->log('miniapp bridge: ' . $e->getMessage());
            return [500, ['ok' => false, 'error' => 'server']];
        }
        $app->tg = $real;
        $app->bridgeMode = false;
        $state = $app->states->get($uid);
        // tahrirlar va xabarlar ichidan oxirgisi asosiy ekran (oldingilari — bildirishnoma kabi)
        return [200, ['ok' => true, 'screens' => $screens, 'menu' => $menu, 'bot_link' => $botLink, 'bot_kind' => $botKind, 'state' => $state['state'] ?? null]];
    }
}
