# IC Site Core (WordPress plugin)

The shared core of every Internet Creation headless site. The plan and decisions live in the framework spec: `../../Headless WP Framework/project_specs.md` ("2a. IC Site Core"). `README.md` lists the settings and filters. Add new features to the framework spec before building.

## Rules
- Nothing client-specific in this plugin. Per-client content types, fields, addresses and wording come through the filters in `includes/settings.php`, from that client's site plugin.
- Never rename stored data: the `enquiry` post type, `_enquiry_*` meta, role names already on users, an existing form address. A rename loses data or breaks a live contact form (401).
- Prefixes: functions `ic_core_` (Website performance keeps `ic_insights_`), options and transients `ic_core_`, constants `IC_CORE_`, log lines `[ic-core]`.
- Enquiries can hold health data: keep them out of GraphQL and the public REST API.
- Standby: if the site's old all-in-one plugin is active (`yeates_revalidate` or `ic_insights_page` already exists), nothing loads. Keep that check until every site has moved. When moving a site, the old plugin must be active before IC Site Core is switched on (the other order crashes that activation).

## Releasing
- The repo is public (updates need no token). Never commit secrets or client data.
- Bump `Version:` and `IC_CORE_VERSION` in `ic-site-core.php` on every change.
- A GitHub release updates every client site. Only release with the user's OK, and test on Yeates first.
- Release zip: `cd ..; zip -qr ic-site-core.zip ic-site-core -x "ic-site-core/.git/*" "ic-site-core/.gitignore" "ic-site-core/tests/*" "ic-site-core/CLAUDE.md" "ic-site-core/project_specs.md" "*.DS_Store"`, attached to the release as `ic-site-core.zip` (the folder name inside must be `ic-site-core`).
- Rollback: release the previous version again with a higher number.

## Checks
- `php -l` every file, then run the local test in `tests/README.md` (expect no warnings), then test on Yeates before releasing.
