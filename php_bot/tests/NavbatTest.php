<?php
// PHP 50: 📥 navbat soatlari, oldindan kanal huquqi tekshiruvi, cron to'xtashi ogohlantirishi, yangi AI tahrirlar (FeedbackTest.php dan keyin).
declare(strict_types=1);

use PostAssist\Handlers\ChannelHandler;
use PostAssist\Keyboards;
use PostAssist\Services\Ai;
use PostAssist\Services\Scheduler;
use PostAssist\Services\Slots;

T::section('AQ. Navbat soatlari, kanal huquqi, cron ogohlantirishi');

// --- Slots: matnni tushunish
T::eq('slots: «9:00, 13:30 19» → daqiqalar', Slots::parse('9:00, 13:30 19'), [540, 810, 1140]);
T::eq('slots: takror va tartib', Slots::parse('19:00 09.00 19:00'), [540, 1140]);
T::eq('slots: 0 — tozalash', Slots::parse('0'), []);
T::eq('slots: noto\'g\'ri soat', [Slots::parse('25:00'), Slots::parse('salom')], [null, null]);
T::eq('slots: 12 tadan ko\'p — rad', Slots::parse('1 2 3 4 5 6 7 8 9 10 11 12 13'), null);
T::eq('slots: label', Slots::label([540, 1140]), '09:00 · 19:00');

$NQ = 7801;
$NQC = -1001000000801;
$textU($NQ, '/start');
$db->exec("INSERT INTO channels (user_id, channel_id, title, is_active, created_at) VALUES (?, ?, 'Navbat kanali', 1, UTC_TIMESTAMP())", [$NQ, $NQC]);
$nqRow = (int) $db->value('SELECT id FROM channels WHERE channel_id = ?', [$NQC]);
$clock = new DateTimeImmutable('2026-12-10 05:00:00', new DateTimeZone('UTC')); // Toshkent 10:00

// kanallar ro'yxatida «🕘 Navbat soatlari»
$textU($NQ, '/channels');
T::check('kanallar ro\'yxatida «🕘 Navbat soatlari»', strpos($lastKb(), 'ch:sl') !== false);

// post yozish → vaqt → «📥 Navbatga» (soatlar yo'q) → sozlash taklifi
$newPost = static function (string $txt) use ($textU, $sendU, $pressU, $NQ, $nqRow, $appU) {
    $textU($NQ, '/newpost');
    $sendU($NQ, ['text' => $txt]);
    if (($appU->states->get($NQ)['state'] ?? '') !== 'post_preview') {
        $pressU($NQ, 'p:ch:' . $nqRow);
    }
    $pressU($NQ, 'p:time');
};
$newPost('Navbat posti 1');
T::check('vaqt tanlashda «📥 Navbatga» tugmasi', strpos($lastKb(), 't:slot') !== false);
$pressU($NQ, 't:slot');
T::check('soatlar sozlanmagan: tushuntirish va sozlash tugmasi', strpos($fake->lastText(), 'hali sozlanmagan') !== false && strpos($lastKb(), 'ch:sl:' . $nqRow) !== false);
$pressU($NQ, 'ch:sl:' . $nqRow);
T::check('sozlash ekrani: misol, tayyor variantlar, qoralama saqlangan', strpos($fake->lastText(), '09:00, 13:00, 19:00') !== false && strpos($lastKb(), 'ch:slp:' . $nqRow . ':1') !== false
    && !empty($appU->states->get($NQ)['data']['back']['data']['draft']));
$textU($NQ, '25:99');
T::check('noto\'g\'ri soat — qayta so\'raladi', strpos($fake->lastText(), 'tushunmadim') !== false && ($appU->states->get($NQ)['state'] ?? '') === 'ch_slots');
$textU($NQ, '09:00, 13:00, 19:00');
$p1 = $db->one("SELECT * FROM scheduled_posts WHERE text = 'Navbat posti 1'");
T::check('soatlar saqlandi va kutilgan post darhol keyingi bo\'sh soatga (bugun 13:00 Toshkent = 08:00 UTC)',
    $db->value('SELECT slots FROM channels WHERE id = ?', [$nqRow]) === '540,780,1140' && $p1 && $p1['scheduled_time'] === '2026-12-10 08:00:00' && $p1['status'] === 'pending');

$newPost('Navbat posti 2');
$pressU($NQ, 't:slot');
T::eq('ikkinchi post — keyingi bo\'sh soat (19:00 = 14:00 UTC)', $db->value("SELECT scheduled_time FROM scheduled_posts WHERE text = 'Navbat posti 2'"), '2026-12-10 14:00:00');
$newPost('Navbat posti 3');
$pressU($NQ, 't:slot');
T::eq('uchinchisi — ertaga 09:00 (04:00 UTC)', $db->value("SELECT scheduled_time FROM scheduled_posts WHERE text = 'Navbat posti 3'"), '2026-12-11 04:00:00');
T::check('javobda vaqt ko\'rsatildi', strpos($fake->texts(), '11.12.2026 09:00') !== false);
$db->exec("UPDATE scheduled_posts SET status = 'cancelled' WHERE text = 'Navbat posti 2'");
$newPost('Navbat posti 4');
$pressU($NQ, 't:slot');
T::eq('bekor qilingan postning soati yana bo\'sh', $db->value("SELECT scheduled_time FROM scheduled_posts WHERE text = 'Navbat posti 4'"), '2026-12-10 14:00:00');
T::check('Slots::next: vaqti o\'tgan soat tanlanmaydi', Slots::next($db, $NQC, [540], new DateTimeZone('Asia/Tashkent'), $clock)->format('Y-m-d H:i') === '2026-12-11 04:00'
    || Slots::next($db, $NQC, [540], new DateTimeZone('Asia/Tashkent'), $clock)->format('Y-m-d H:i') === '2026-12-12 04:00');
$pressU($NQ, 'ch:slp:' . $nqRow . ':2');
T::eq('tayyor variant «10 · 18»', $db->value('SELECT slots FROM channels WHERE id = ?', [$nqRow]), '600,1080');
$pressU($NQ, 'ch:slp:' . $nqRow . ':0');
T::check('tozalash', $db->value('SELECT slots FROM channels WHERE id = ?', [$nqRow]) === null && strpos($fake->lastText(), 'o\'chirildi') !== false);
$pressU(7701, 'ch:slp:' . $nqRow . ':1');
T::check('begona foydalanuvchi boshqa kanal soatlarini o\'zgartira olmaydi', $db->value('SELECT slots FROM channels WHERE id = ?', [$nqRow]) === null);
// orqaga: qoralama yo'qolmaydi
$newPost('Navbat posti 5');
$pressU($NQ, 't:slot');
$pressU($NQ, 'ch:sl:' . $nqRow);
$pressU($NQ, 'ch:slb');
T::check('«Orqaga» — qoralama tiklanib, vaqt tanlashga qaytadi', ($appU->states->get($NQ)['state'] ?? '') === 'post_time' && strpos($lastKb(), 't:slot') !== false);
$textU($NQ, '+30');
T::check('so\'ng oddiy vaqt bilan ham saqlanadi', (int) $db->value("SELECT COUNT(*) FROM scheduled_posts WHERE text = 'Navbat posti 5'") === 1);
foreach (['uz', 'ru', 'en'] as $l) {
    T::check("[$l] navbat matnlari bor", PostAssist\I18n::t('sl_ask', $l) !== 'sl_ask' && PostAssist\I18n::t('btn_t_slot', $l) !== 'btn_t_slot' && PostAssist\I18n::t('rw_warn', $l) !== 'rw_warn');
}

// --- oldindan kanal huquqi tekshiruvi
$schedU = new Scheduler($appU, static function (int $m): void {
});
$botId = ChannelHandler::botId($appU);
$db->exec("UPDATE scheduled_posts SET status = 'cancelled' WHERE user_id = ?", [$NQ]);
$db->exec("INSERT INTO scheduled_posts (user_id, channel_id, post_type, text, scheduled_time, status, created_at) VALUES (?, ?, 'text', 'Huquq posti', ?, 'pending', UTC_TIMESTAMP())",
    [$NQ, $NQC, $clock->modify('+40 minutes')->format('Y-m-d H:i:s')]);
$db->exec("DELETE FROM bot_settings WHERE k = 'rights_tick'"); // oldingi testlar soati kelajakda edi
$fake->reset();
$fake->members[$NQC . '|' . $botId] = ['status' => 'administrator', 'can_post_messages' => true];
T::eq('bot admin — ogohlantirish yo\'q', $schedU->rightsPreflight(), 0);
$clock = $clock->modify('+11 minutes');
$fake->members[$NQC . '|' . $botId] = ['status' => 'administrator', 'can_post_messages' => false];
$fake->reset();
T::eq('«Xabar joylash» huquqi yo\'q — egasiga oldindan xabar', $schedU->rightsPreflight(), 1);
T::check('xabarda kanal, sabab, post vaqti', strpos($fake->lastText(), 'Navbat kanali') !== false && strpos($fake->lastText(), 'Xabar joylash') !== false
    && strpos($fake->lastText(), '10.12.2026 10:40') !== false && (int) ($fake->of('sendMessage')[0]['chat_id'] ?? 0) === $NQ);
$clock = $clock->modify('+11 minutes');
T::eq('6 soat ichida qayta ogohlantirilmaydi', $schedU->rightsPreflight(), 0);
$clock = $clock->modify('+2 minutes');
T::eq('10 daqiqada bir marta ishlaydi', $schedU->rightsPreflight(), 0);
$db->exec('UPDATE channels SET rights_warned_at = NULL WHERE id = ?', [$nqRow]);
$clock = $clock->modify('+11 minutes');
unset($fake->members[$NQC . '|' . $botId]);
$fake->reset();
T::eq('bot chiqarilgan (400) — «kanal topilmadi»', [$schedU->rightsPreflight(), strpos($fake->lastText(), 'topilmadi') !== false], [1, true]);
$db->exec('UPDATE channels SET rights_warned_at = NULL WHERE id = ?', [$nqRow]);
$clock = $clock->modify('+11 minutes');
$fake->forced['getChatMember'] = [['ok' => false, 'error_code' => 502, 'description' => 'Bad Gateway']];
T::eq('Telegram vaqtincha javob bermasa — jim', $schedU->rightsPreflight(), 0);
$db->exec("UPDATE scheduled_posts SET status = 'cancelled' WHERE text = 'Huquq posti'");

// --- cron to'xtadi: adminlarga ogohlantirish (zaxira webhook orqali), 6 soatda bir marta
$db->exec("DELETE FROM bot_settings WHERE k IN ('cron_alert', 'webhook_tick')");
$db->exec("INSERT INTO bot_settings (k, v, updated_at) VALUES ('cron_last', ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE v = VALUES(v)", [$clock->modify('-25 minutes')->format('Y-m-d H:i:s')]);
$fake->reset();
$fbOk = $schedU->fallbackTick(5);
$toAdmin = array_filter($fake->of('sendMessage'), static function ($c) use ($ADMIN) {
    return (int) ($c['chat_id'] ?? 0) === $ADMIN && strpos((string) ($c['text'] ?? ''), 'Cron 25 daqiqadan') !== false;
});
T::check('cron 25 daqiqa ishlamagan — zaxira ishladi va admin ogohlantirildi', $fbOk === true && count($toAdmin) === 1);
$clock = $clock->modify('+2 minutes');
$fake->reset();
$schedU->fallbackTick(5);
T::check('keyingi daqiqada qayta ogohlantirmaydi', strpos($fake->texts(), 'Cron') === false);
T::eq('5 daqiqalik to\'xtash — ogohlantirish yo\'q', $schedU->cronStaleAlert(5), false);
$db->exec("DELETE FROM bot_settings WHERE k = 'cron_alert'");
$db->exec("DELETE FROM bot_settings WHERE k = 'cron_last'");
$db->exec("DELETE FROM bot_settings WHERE k = 'webhook_tick'");
$fake->reset();
$schedU->fallbackTick(5);
T::check('cron hech qachon ishlamagan bo\'lsa ogohlantirmaydi (check.php ko\'rsatadi)', strpos($fake->texts(), 'Cron') === false);

// --- yangi AI tahrirlar
T::check('AI tahrir: imlo, heshteg, CTA tugmalari', strpos(json_encode(Keyboards::aiEdits('uz')), 'ai:e:fix') !== false && strpos(json_encode(Keyboards::aiEdits('uz')), 'ai:e:tags') !== false
    && strpos(json_encode(Keyboards::aiEdits('uz')), 'ai:e:cta') !== false);
T::check('AI tahrir promptlari: imlo faqat xato, heshteg 3–5, CTA havola o\'ylab topmaydi', strpos(Ai::editPrompt('M', 'fix'), "o'zgarmasin") !== false
    && strpos(Ai::editPrompt('M', 'tags'), '3–5') !== false && strpos(Ai::editPrompt('M', 'cta'), 'havola') !== false && in_array('cta', Ai::EDITS, true));
T::check('Mini App tahririda ham yangi amallar', strpos(file_get_contents(dirname(__DIR__) . '/app.php'), 'value="tags"') !== false);
