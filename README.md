# IC Site Core

The shared WordPress plugin behind Internet Creation's headless sites (WordPress editor, Next.js website on Vercel). Every client site runs:

- **IC Site Core** (this plugin): the parts every site needs, the same everywhere, updated from GitHub releases.
- **A site plugin** (`<client>-site`): only that client's content types, fields and the filters below.
- **IC Menu Manager**: the branded, simplified dashboard (separate plugin).

## What it does

| Part | File | What it does |
|---|---|---|
| Website connection | `includes/frontend.php` | Tells the website to refresh when content is saved. Points Preview and View at the website. Sends visitors away from WordPress's own pages. Keeps the CMS out of search engines. |
| Draft previews | `includes/preview.php` | Lets the preview robot user see drafts and unsaved changes through GraphQL. Nobody else can. |
| Roles | `includes/roles.php` | Staff role (content and enquiries), and the two robot roles for the website. |
| Enquiries | `includes/enquiries.php` | The contact form's private address, the private `enquiry` content type, emails, rate limits, and automatic deletion. |
| Email | `includes/email.php` | Sends all WordPress email through Brevo (Settings → Email (Brevo)). |
| Website performance | `includes/insights.php` | Dashboard → Website performance and the dashboard card: Google Analytics, Search Console and PageSpeed figures from the website's `/api/insights/*` addresses. |
| Updates | `includes/class-ic-core-updater.php` | Offers new GitHub releases as normal WordPress updates. |

## Settings (wp-config.php, never in code)

| Setting | Needed | What it is |
|---|---|---|
| `IC_CORE_FRONTEND_URL` | Yes | The website's address, no trailing slash |
| `IC_CORE_REVALIDATE_SECRET` | Yes | Same as `REVALIDATE_SECRET` in Vercel |
| `IC_CORE_PREVIEW_SECRET` | For Preview | Same as `PREVIEW_SECRET` in Vercel |
| `IC_CORE_VERCEL_BYPASS` | No | Vercel's protection bypass, for private preview sites |
| `IC_CORE_SMTP_LOGIN`, `IC_CORE_SMTP_KEY` | No | Brevo login and key, instead of saving them on the settings page |
| `IC_CORE_UPDATER_GITHUB_TOKEN` | No (the repo is public) | Only to raise GitHub's limit on update checks |

Yeates' older names (`YEATES_FRONTEND_URL` and so on) are also read, so Yeates moved across without editing wp-config.php.

## Filters for the site plugin

| Filter | Default | Example |
|---|---|---|
| `ic_core_url_bases` | none (pages only) | `array( 'team_member' => '/our-team/' )` |
| `ic_core_revalidate_types` | pages plus every type in `ic_core_url_bases` | add a type that refreshes the site but has no page of its own |
| `ic_core_enquiry_fields` | name, email, phone, contact_by, message | `key => array( label, max length, required )`. The website sends the same keys |
| `ic_core_enquiry_list_columns` | none | `array( 'physio' )` adds that question as a column in the Enquiries list |
| `ic_core_enquiry_namespace` | `ic/v1` | Yeates keeps `yeates/v1`, because its website already calls it |
| `ic_core_roles` | `site_staff`, `ic_enquiries`, `ic_preview` | Keep existing names when a site already has users |
| `ic_core_settings_page` | `site-settings` | The ACF options page whose save refreshes the website |

The site's ACF "Site settings" page should have two fields that this plugin reads: `enquiry_email` (where enquiries go; default the admin email) and `enquiry_retention_days` (default 90, at least 7).

Action `ic_core_loaded` runs once the features are loaded. To refresh the website after changing content in code, call `ic_core_revalidate( 'reason' )`.

## Moving a site that has its own all-in-one plugin

If the site plugin still contains these features, IC Site Core **stands by**. It loads nothing and shows a notice. Install and activate IC Site Core first, then update the site plugin to its slim version, and IC Site Core takes over on the next page load. Stored names never change: the `enquiry` type, the `_enquiry_*` fields, users' roles and the form's address all stay the same.
