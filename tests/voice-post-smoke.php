<?php
declare(strict_types=1);

// Verifies that voice posts behave as attachments only and never surface as music.
$_SERVER["HTTP_HOST"]       ??= "govnoeed.ru";
$_SERVER["SERVER_NAME"]     ??= "govnoeed.ru";
$_SERVER["SERVER_PROTOCOL"] ??= "HTTP/1.1";
$_SERVER["REQUEST_METHOD"]  ??= "GET";
$_SERVER["REQUEST_URI"]     ??= "/";
$_SERVER["REMOTE_ADDR"]     ??= "127.0.0.1";
$_SERVER["SCRIPT_NAME"]     ??= "/index.php";
$_SERVER["HTTP_USER_AGENT"] ??= "cli-test";

require __DIR__ . "/../bootstrap.php";
bootstrap_openvk();

use Chandler\Database\DatabaseConnection;
use openvk\Web\Models\Repositories\Audios;
use openvk\Web\Models\Repositories\Users;

header("Content-Type: application/json");
$db   = DatabaseConnection::i()->getConnection();
$out  = [];

try {
    $db->query("BEGIN");

    $users = new Users();
    $uid   = (int) $db->query("SELECT id FROM profiles WHERE deleted = 0 ORDER BY id LIMIT 1")->fetchField();
    $user  = $users->get($uid);

    $out["profile"] = $uid;

    // Simulate a voice post row exactly as VoicePresenter creates it.
    $before = $db->query("SELECT COUNT(*) FROM audios WHERE owner = ? AND context_voice = 0", $uid)->fetchField();

    $db->query("INSERT INTO audios
        (owner, virtual_id, created, hash, length, segment_size, kid, `key`, token,
         performer, name, genre, explicit, unlisted, processed, context_id, context_unlisted,
         context_vid, context_voice)
        VALUES (?, (SELECT COALESCE(MAX(virtual_id),0)+1 FROM audios a2 WHERE a2.owner = ?),
                ?, REPEAT('a',128), 12, 1, RANDOM_BYTES(16), RANDOM_BYTES(16), RANDOM_BYTES(28),
                'Tester', '12 s', 'Speech', 0, 1, 1, ?, 1, 999, 1)",
        $uid, $uid, time(), $uid);

    $voiceId = (int) $db->getInsertId();
    $out["inserted_id"] = $voiceId;

    // 1. not in My Audios
    $uploaded = [];
    foreach ((new Audios())->getByUploader($user) as $a) {
        $uploaded[] = $a->getId();
    }
    $out["my_audios_contains_voice"] = in_array($voiceId, $uploaded, true);
    $out["my_audios_count"]          = sizeof($uploaded);
    $out["my_audios_before"]         = (int) $before;

    // 2. not in the global catalogue / new / popular
    $inGlobal = false;
    foreach ((new Audios())->getGlobal(Audios::ORDER_NEW) as $a) {
        if ($a->getId() === $voiceId) { $inGlobal = true; break; }
    }
    $out["global_contains_voice"] = $inGlobal;

    $inNew = false;
    foreach ((new Audios())->getNew() as $a) {
        if ($a->getId() === $voiceId) { $inNew = true; break; }
    }
    $out["new_contains_voice"] = $inNew;

    // 3. flag + attachment token resolution
    $audio = (new Audios())->get($voiceId);
    $out["isVoicePost"] = $audio->isVoicePost();
    $out["pretty_id"]   = $audio->getPrettyId();
    $out["is_unlisted"] = $audio->isUnlisted();

    // 4. the "voice" attachment token resolves to it
    $parsed = parseAttachments(["voice" . $audio->getPrettyId()], ["audio", "voice", "note", "doc"]);
    $out["attachment_resolves"] = sizeof($parsed) === 1 && $parsed[0]->getId() === $voiceId;

    // 5. the same token must NOT resolve as music
    $asMusic = parseAttachments(["audio" . $audio->getPrettyId()], ["audio", "voice", "note", "doc"]);
    $out["audio_token_resolves_to_voice"] = sizeof($asMusic) === 1;
    $out["audio_token_should_be_false"]  = sizeof($asMusic) === 0;

    $out["ok"] = true;
} catch (Throwable $e) {
    $out["ok"] = false;
    $out["error"] = get_class($e) . ": " . $e->getMessage();
} finally {
    try { $db->query("ROLLBACK"); } catch (Throwable $e) {}
    $out["rolled_back"] = true;
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";