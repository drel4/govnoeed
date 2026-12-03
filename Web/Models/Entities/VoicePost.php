<?php

declare(strict_types=1);

namespace openvk\Web\Models\Entities;

use openvk\Web\Models\Repositories\Audios;

/**
 * A voice post.
 *
 * Stored exactly like any other Audio (same encryption/DASH pipeline), but marked as an
 * instance-context attachment: `context_id` is the uploader, `context_vid` its per-user
 * counter and `context_voice` flags the row. That has three consequences:
 *
 *  - the pretty id becomes "<uid>_<n>" through the normal context-attachment mechanism,
 *    so it can be attached to a wall post or comment with the usual `audio<uid>_<n>` token;
 *  - library queries filter the flag out, so voice posts never appear in My Audios,
 *    searches, the global catalogue or playlists (see Audios::getByUploader() etc.);
 *  - being unlisted keeps them out of every "attach music" picker as well.
 *
 * Nothing else is duplicated: transcoding, encryption keys, original-mp3 export and
 * listen counting are inherited from Audio.
 */
class VoicePost extends Audio
{
    public function isVoicePost(): bool
    {
        return true;
    }

    public function isUnlisted(): bool
    {
        return true;
    }

    /**
     * Marks this record as a voice post. Must be called before setFile() so that the
     * per-user contextual virtual id is assigned by the normal save path.
     */
    public function setAsVoicePost(int $uploader): void
    {
        $this->setOwner($uploader);
        $this->stateChanges("context_id", $uploader);
        $this->stateChanges("context_unlisted", 1);
        $this->stateChanges("context_voice", 1);
        $this->stateChanges("unlisted", 1);
    }

    public static function fromAudio(Audio $audio): ?self
    {
        if (!$audio->isVoicePost()) {
            return null;
        }

        return new self($audio->getRecord());
    }
}