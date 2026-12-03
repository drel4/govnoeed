<?php
declare(strict_types=1);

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

use openvk\Web\Models\Entities\VoicePost;
use openvk\Web\Models\Repositories\Audios;

header("Content-Type: application/json");
$out = [];

// copy a real webm into a proper upload-shaped array
$src = "/tmp/vtest.webm";
$tmp = tempnam(sys_get_temp_dir(), "voice");
copy($src, $tmp);

// Normalise exactly like VoicePresenter does: WebM/Opus carries no stream duration.
$wav = tempnam(sys_get_temp_dir(), "voice") . ".wav";
exec(sprintf("ffmpeg -hide_banner -loglevel error -y -i %s -vn -ac 1 -ar 16000 -c:a pcm_s16le %s",
    escapeshellarg($tmp), escapeshellarg($wav)), $o, $rc);
$out["normalise_rc"] = $rc;
$out["normalise_bytes"] = file_exists($wav) ? filesize($wav) : 0;

$file = [
    "name"     => "voice.wav",
    "type"     => "audio/wav",
    "tmp_name" => $wav,
    "error"    => UPLOAD_ERR_OK,
    "size"     => filesize($wav),
];

try {
    $voice = new VoicePost();
    $out["isVoicePost_before_save"] = $voice->isVoicePost();
    $voice->setAsVoicePost(1);
    $out["isVoicePost_after_flag"]  = $voice->isVoicePost();
    $voice->setName("5 s");
    $voice->setPerformer("Tester");
    $voice->setGenre("Speech");
    $voice->setExplicit(false);
    $voice->setUnlisted(true);

    $t0 = microtime(true);
    $voice->setFile($file);
    $out["setFile_seconds"] = round(microtime(true) - $t0, 2);

    $voice->save();
    $id = $voice->getId();
    $out["saved_id"] = $id;

    $a = (new Audios())->get($id);
    $out["isVoicePost"] = $a->isVoicePost();
    $out["pretty_id"]   = $a->getPrettyId();
    $out["length"]      = $a->getLength();

    $h = $a->getFileName();
    $dir = dirname($h);
    $hash = basename($h, ".mpd");
    $out["mpd"] = file_exists("$dir/$hash.mpd");
    $frag = glob("$dir/{$hash}_fragments/*.mp3");
    if ($frag) {
        $out["mp3"] = basename($frag[0]);
        $out["mp3_bytes"] = filesize($frag[0]);
        $out["probe"] = trim(shell_exec("ffprobe -v error -show_entries " .
            "stream=codec_name,sample_rate,channels,bit_rate -of csv=p=0 " . escapeshellarg($frag[0])));
    }

    // clean up so no test data stays behind
    $a->delete(false);
    $out["cleaned"] = true;
    $out["ok"] = true;
} catch (Throwable $e) {
    $out["ok"] = false;
    $out["error"] = get_class($e) . ": " . $e->getMessage();
    $out["trace"] = explode("\n", $e->getTraceAsString())[0] ?? "";
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";