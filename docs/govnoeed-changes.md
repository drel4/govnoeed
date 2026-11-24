# Govnoeed change map

Fork: [drel4/govnoeed](https://github.com/drel4/govnoeed), based on upstream
[`7949be9096320b454a627a93fe7217c56c2c1383`](https://github.com/OpenVK/openvk/commit/7949be9096320b454a627a93fe7217c56c2c1383).
**All README files are deliberately unchanged.** This document marks the added
files and modified integration points. Credentials, private configuration,
database contents, user uploads and temporary test-account data are not included.

## New Stories files

| File | Added functionality |
| --- | --- |
| [StoriesService.php](../Web/Services/StoriesService.php) | Central visibility/expiry checks, media storage/transcoding, music composition, upload tickets, views, likes, comments, wall reposts, reports and deletion. |
| [stories-v1.sql](../install/custom/stories-v1.sql) | Additive stories, upload and social-interaction tables. No upstream numbered migration is reused. |
| [Stories API handler](../VKAPI/Handlers/Stories.php) | VK-style get/upload/save/delete/viewer methods; instance comment, repost, report and music-search extensions. |
| [StoriesPresenter.php](../Web/Presenters/StoriesPresenter.php) | Multipart upload, signed private-media delivery and canonical story page. |
| [Admin/Stories.latte](../Web/Presenters/templates/Admin/Stories.latte) | Moderation filters, preview, deletion reason and report resolution. |
| [Stories/View.latte](../Web/Presenters/templates/Stories/View.latte) | Direct story page and viewer entry point. |
| [stories.js](../Web/static/js/stories.js) | Avatar strip (`populate`), upload/music composer (`compose`), timed viewer (`view`), keyboard/touch navigation, likes/comments/reposts and overflow actions. |
| [stories.css](../Web/static/css/stories.css) | Classic OpenVK-style strip/dialog/viewer, mobile layout, graphical SVG play/pause controls, native like sprite with edge blending and sprite-row clipping. |
| [stories-cleanup.php](../bin/stories-cleanup.php) | Old media and metadata retention cleanup, expired upload tickets and orphan-file removal. |
| [instance-stories.md](instance-stories.md) | Feature behavior, API methods/parameters, limits, deployment requirements, retention and verification performed. |

## Stories changes inside existing files

| File | Where changes were added |
| --- | --- |
| [Likes.php](../VKAPI/Handlers/Likes.php) | `type === 'story'` branches inside `add`, `delete`, `isLiked` and `getList`; existing entity behavior is retained. |
| [AdminPresenter.php](../Web/Presenters/AdminPresenter.php) | New `renderStories()` method at the start of the class: admin authorization, filtered listing, media preview and moderation POST handling. |
| [Wall/Feed.latte](../Web/Presenters/templates/Wall/Feed.latte) | `<section class="ovk-stories">` between feed sections and the post composer, with local/global selection. |
| [Main layout](../Web/Presenters/templates/@layout.latte) | Load `js/stories.js` and `css/stories.css` beside the existing `options.js` asset. |
| [Admin layout](../Web/Presenters/templates/Admin/@layout.latte) | `/admin/stories` sidebar item after Music. |
| [routes.yml](../Web/routes.yml) | First four routes: upload, signed media, canonical story and admin moderation. |
| [di.yml](../Web/di.yml) | `StoriesPresenter` service registration. |
| [English strings](../locales/en.strings) | Appended `/* Instance stories */` block. |
| [Russian strings](../locales/ru.strings) | Appended `/* Instance stories */` block. |

### Behavior and compatibility boundaries

- Photos/videos with optional instance music; stories disappear after 24 hours.
- Local sections show followed authors; global sections respect privacy, blocking
  and authors opting out of global feeds.
- **Repost** is a primary action and publishes a canonical story link to the wall.
  Report and owner/admin deletion are inside the **⋯ menu**.
- The native OpenVK like graphic is retained. Play/pause uses SVG, not text glyphs.
- Moderation is at `/admin/stories`. Media is retained until 30 days past original
  expiry, then removed by the cleanup job.
- API shapes were informed by VToasters Lite source; actual Android-client
  compatibility has not been verified. Instance comment/repost/music endpoints
  are extensions, not claims of full VK API parity.

## Existing Govnoeed interface additions

| File | Where changes were added |
| --- | --- |
| [openvk.cls.js](../Web/static/js/openvk.cls.js) | Funny setting and Dinnerbone checkbox rows at the beginning of `openJsSettings()`'s settings table. |
| [options.js](../Web/static/js/options.js) | Two appended, commented IIFEs: Dinnerbone's 180-degree page rotation, and Funny setting's small instantaneous pointer-avoidance steps for logout/deactivation links. Both settings are device-local and AJAX-aware. |
| [English strings](../locales/en.strings), [Russian strings](../locales/ru.strings) | Added `funny_setting` labels. Existing customized cookie-banner copy is also preserved from the deployed instance. |

## Public branding assets

- [Standard header](../Web/static/img/header_custom.png)
- [High-resolution header](../Web/static/img/header_custom_2x.png)
- [Small default avatar](../Web/static/img/camera_50.png)
- [Large default avatar](../Web/static/img/camera_200.png)
- [404 illustration](../Web/static/img/error/404.png)

## Not published

PHP/MariaDB package updates, nginx/systemd settings, SMTP/database credentials,
SSH keys and account moderation are server administration, not application source
changes. They are not published here. The separately installed Midnight theme is
not vendored. Use upstream example configuration with your own credentials and
follow the Stories requirements in [instance-stories.md](instance-stories.md).

## Reviewable implementation commits

- [Interface options and localized Funny setting](https://github.com/drel4/govnoeed/commit/d286414588ee908b40e7d9020752cf22c7526d95)
- [Public branding assets](https://github.com/drel4/govnoeed/commit/1fa0fff6)
- [Stories backend, API, frontend and moderation](https://github.com/drel4/govnoeed/commit/e90f8d55)
