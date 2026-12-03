<?php

declare(strict_types=1);

namespace openvk\Web\Presenters;

use openvk\Web\Models\Entities\VoicePost;
use openvk\Web\Models\Repositories\Audios;

/**
 * Receives a recorded voice post from the composer and returns the attachment token the
 * post form has to carry.
 *
 * The browser records via MediaRecorder and posts a single audio blob here; the file is
 * then processed by the same Audio pipeline as music (DASH + AES), so playback and
 * seeking reuse the existing player. The response mirrors what the composer expects from
 * the other "quick upload" endpoints: a small JSON object with the attachment descriptor.
 */
final class VoicePresenter extends OpenVKPresenter
{
    private const MAX_VOICE_SECONDS = 180;
    private const MAX_VOICE_BYTES   = 25 * 1024 * 1024;

    protected $presenterName = "voice";

    /**
 * Container formats a MediaRecorder can produce. They are transcoded to WAV before being
 * handed to the audio pipeline: OpenVK's duration probe relies on a per-stream `duration`
 * field, which WebM/Opus does not reliably carry ("duration=N/A"), and the rest of the
 * pipeline (music uploads) is fed real files that always have it.
 */
private const VOICE_SOURCE_EXTENSIONS = ["webm", "ogg", "m4a", "mp4", "aac"];

/**
     * Normalises a browser recording into a WAV file that Audio::setFile() can measure.
     * Returns a path to the temporary file; the caller owns it.
     */
    private function normaliseRecording(array $file): string
    {
        $source = $file["tmp_name"];
        $target = tempnam(sys_get_temp_dir(), "voice") . ".wav";

        $command = sprintf(
            "ffmpeg -hide_banner -loglevel error -y -i %s -vn -ac %d -ar %d -c:a pcm_s16le %s",
            escapeshellarg($source),
            (int) \openvk\Web\Models\Entities\Audio::VOICE_CHANNELS,
            (int) \openvk\Web\Models\Entities\Audio::VOICE_SAMPLE_RATE,
            escapeshellarg($target)
        );

        $output = [];
        $status = 0;
        exec($command . " 2>&1", $output, $status);

        if ($status !== 0 || !file_exists($target) || filesize($target) === 0) {
            @unlink($target);
            throw new \RuntimeException("The recording could not be decoded");
        }

        return $target;
    }

    public function renderUpload(): void
    {
        header("Content-Type: application/json; charset=utf-8");
        header("Cache-Control: no-store");

        try {
            if ($_SERVER["REQUEST_METHOD"] !== "POST") {
                throw new \RuntimeException("POST required");
            }

            if (is_null($this->user->identity)) {
                throw new \RuntimeException("Not logged in");
            }

            $this->assertNoCSRF();

            $file = $_FILES["voice"] ?? null;
            if (!$file || ($file["error"] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new \RuntimeException("No recording received");
            }

            if ($file["size"] > self::MAX_VOICE_BYTES) {
                throw new \RuntimeException("Recording is too large");
            }

            $duration = (int) round((float) ($_POST["duration"] ?? 0));
            if ($duration > self::MAX_VOICE_SECONDS) {
                throw new \RuntimeException("Recording is too long");
            }

            $uploader = $this->user->identity;
            $length   = ($duration > 0 ? $duration : 1) . " " . tr("voice_seconds_short");

            $voice = new VoicePost();
            $voice->setAsVoicePost($uploader->getId());
            $voice->setName($length);
            $voice->setPerformer($uploader->getCanonicalName());
            $voice->setGenre("Speech");
            $voice->setExplicit(false);
            $voice->setUnlisted(true);

            // Recordings arrive as WebM/Opus which has no reliable stream duration, so they
            // are normalised to 16 kHz mono WAV first. This also means the encoder always
            // receives exactly the sample rate it will output.
            $wav = $this->normaliseRecording($file);
            $normalised = [
                "name"     => "voice.wav",
                "type"     => "audio/wav",
                "tmp_name" => $wav,
                "error"    => UPLOAD_ERR_OK,
                "size"     => filesize($wav),
            ];

            try {
                $voice->setFile($normalised);
            } catch (\DomainException | \RuntimeException $e) {
                @unlink($wav);
                error_log("Voice setFile: " . get_class($e) . ": " . $e->getMessage());
                throw new \RuntimeException(tr("media_file_corrupted_or_too_large"));
            }

            @unlink($wav);

            $voice->save();

            $audio = (new Audios())->get($voice->getId());
            if (!$audio || !$audio->isVoicePost()) {
                throw new \RuntimeException("Voice post was not stored");
            }

            echo json_encode([
                "id"       => $audio->getPrettyId(),
                "type"     => "voice",
                "duration" => $audio->getLength(),
                "title"    => $audio->getTitle(),
                "player"   => $audio->getVirtualId(),
                "url"      => $audio->getOriginalURL(true),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (\Throwable $e) {
            http_response_code(400);
            $known = $e instanceof \RuntimeException;
            @file_put_contents("/tmp/voice-upload-debug.log",
                date("c") . " " . get_class($e) . ": " . $e->getMessage()
                . " @ " . $e->getFile() . ":" . $e->getLine() . "\n", FILE_APPEND);

            echo json_encode([
                "error" => [
                    "error_code" => 129,
                    "error_msg"  => $known ? $e->getMessage() : tr("error"),
                    "debug"      => OPENVK_ROOT_CONF["openvk"]["debug"] ? get_class($e) . ": " . $e->getMessage() : null,
                ],
            ], JSON_UNESCAPED_UNICODE);
        }

        exit;
    }
}