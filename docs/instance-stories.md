# govnoeed.ru Stories

Instance extension, built against OpenVK `7949be9096320b454a627a93fe7217c56c2c1383`.
The existing Dinnerbone/Funny settings, themes, branding and messaging are preserved.

## Website

Stories appear between feed tabs and the post composer. Local sections show your own
stories and people you follow; global sections show visible stories across the
instance, excluding authors who opted out of the global feed. Privacy, deleted and
banned accounts, and profile blocks are respected. Rings are segmented per story;
unseen segments are blue, seen segments gray.

New story supports JPEG/PNG/WebP and MP4/MOV/WebM/Matroska. Maximum upload: 50,000,000
bytes, video length 60 seconds, source resolution 24 megapixels. Media is normalized
to JPEG or H.264/AAC MP4, with EXIF photo orientation applied. Music is chosen from
available instance audios, with a start offset in seconds. Music replaces the
original video's soundtrack; photos with music become 7-second videos.

Stories last 24 hours. Authors choose everyone, followers, friends, or only-me
visibility, and can disable comments and reposts. Likes and views are idempotent.
Comments are plain text, maximum 2,000 characters, and can be removed by their
author, the story owner, or an admin. Public, share-enabled stories can be reposted
to the viewer's wall as a canonical story link. The link becomes unavailable when
the story expires or is deleted. Reposting does not extend the original expiry.
Repost is a primary action; reporting and deletion are in the **⋯** menu.

The viewer supports keyboard arrows, Escape, Space, touch swipes, and pause/play.
Opening comments or the overflow menu pauses playback. Background tabs pause too.
Russian and English translations are included. Native OpenVK AJAX navigation is
supported without duplicate initialization.

Moderation is at `/admin/stories`: active, reported, expired and deleted filters,
media preview, removal reason and report resolution. Access uses the existing
admin permission. Moderators can preview private/expired/deleted media during
retention; ordinary users cannot bypass story visibility using a direct route.

## VK-style API

Requests use OpenVK's existing token authorization. Browser roaming writes require
POST and a valid native CSRF hash. Standard OpenVK write rate limits apply.

| Method | Parameters / response |
| --- | --- |
| `stories.get` | `owner_id=0`, `section=local\|global`, `count`, `offset`; owner-grouped `items`, `profiles`, `groups` |
| `stories.getById` | `stories=owner_id_story_id,...`; `items`, `profiles`, `groups` |
| `stories.getPhotoUploadServer` | Returns `upload_url`, `user_id`, media limits |
| `stories.getVideoUploadServer` | Same, for video |
| upload URL | Multipart POST `file` (also accepts `photo`, `video_file`, `video`); returns `response.upload_result` and top-level `upload_result` |
| `stories.save` | `upload_results`, optional `caption`, `privacy`, `audio_id`, `audio_start`, `allow_comments`, `allow_share`; returns `count`, `items` |
| `stories.markSeen` | `owner_id`, `story_id`; returns `1` |
| `stories.getViewers` | Author/admin only; `owner_id`, `story_id`, `offset`, `count`, `extended` |
| `likes.add`, `likes.delete` | `type=story`, `owner_id`, `item_id`; returns `likes` |
| `likes.isLiked` | Same plus own `user_id`; returns `liked`, `copied` |
| `likes.getList` | `type=story`, `owner_id`, `item_id`, `offset`, `count`, `extended`, `skip_own` |
| `stories.delete` | `owner_id`, `story_id`, optional moderator `reason` |
| `stories.getArchive` | Own retained expired stories; `count`, `offset` |

Instance extensions (not claims of official VK parity):

| Method | Parameters / response |
| --- | --- |
| `stories.searchAudio` | `q`, `count`; playable instance audio choices |
| `stories.getComments` | `owner_id`, `story_id`, `offset`, `count`; `items`, `profiles` |
| `stories.createComment` | `owner_id`, `story_id`, `message`; `comment_id` |
| `stories.deleteComment` | `owner_id`, `story_id`, `comment_id` |
| `stories.repost` | `owner_id`, `story_id`, optional `message`; `success`, wall virtual `post_id`, `reposts_count` |
| `stories.report` | `owner_id`, `story_id`, `reason` (1–500 characters) |

Legacy client request names and story/photo/video JSON fields were cross-checked
against [VToasters Lite](https://github.com/vtosters/lite), especially its
`com/vk/api/stories` and `com/vk/dto/stories` smali. Actual Android-client operation
has **not** been verified; this is the supported story subset, not full VK parity.
Group stories, direct-message stories, masks, stickers, polls and live streaming
are not implemented. Comments use the extension endpoints above, not VK's direct
message reply mechanism.

## Storage and maintenance

Apply `install/custom/stories-v1.sql` to the instance DB. All new tables are prefixed
`ovk_story` (plus `ovk_stories`); no upstream numbered migration is reused.
Media is private under `/opt/govnoeed/storage/stories/`, delivered through a signed,
short-lived `/stories/media/{id}/{media|poster}` URL and nginx's internal-only
`/internal-stories/` alias. URLs are bearer capabilities issued only after
visibility checks; do not publish a private story's media URL. Deletion, expiry,
and author deletion/ban are rechecked during delivery. Owner archive URLs have a
separate signature scope. Upload tickets expire after 15 minutes, are single-use,
and can only be saved by their author. Save requests are serialized per ticket.

Dependencies: PHP GD, EXIF (optional orientation support), fileinfo, PDO MySQL,
ffmpeg/ffprobe with libx264 and AAC, and GNU timeout. Video processing uses two
encoder threads and a 120-second subprocess timeout. PHP processing limit is 180
seconds and nginx FastCGI read timeout is 190 seconds.

Daily cron `/etc/cron.d/govnoeed-stories` runs `bin/stories-cleanup.php` as www-data
at 04:17 server time. It removes stories/media more than 30 days past expiry,
unpublished uploads older than one hour, expired upload tickets, and orphaned
encoder files older than two hours. Its log is `logs/stories-cleanup.log`. Reposted
wall links remain on walls but no longer resolve after original story expiry.

Pre-install source and nginx backup:
`/var/backups/govnoeed-stories-20261124-234053/before.tgz`, with a file manifest
alongside it. Restore only this feature's changed files when rolling back, to avoid
overwriting later site edits. New schema is additive and can remain if code is
rolled back. Existing website credentials are not embedded in this extension.

## Verification performed

- PHP syntax and JavaScript syntax checks.
- Transaction-rolled-back service checks for privacy, expiry, follows, likes/views,
  comments, report deduplication, permission boundaries and moderation.
- Real multipart browser photo/video uploads and instance music composition.
- HTTP media fetching and range requests; unsigned/internal/private/deleted/expired
  access rejection; invalid MIME and reused-ticket rejection.
- Photo plus offset audio transcode and repeated save/repost idempotency.
- Browser viewer playback, likes, plain-text comments, visible reposts, overflow
  actions, report-to-admin deletion workflow, mobile layout and Russian strings.
- Isolated test account, tokens, ACL entries, posts and media are removed afterward.
