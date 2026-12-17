# IC Site Core – Project Spec

The full plan, approved 17 Dec 2026, is in the framework spec: `../../Headless WP Framework/project_specs.md`, section "2a. IC Site Core". This file records this plugin's own versions.

## 1.0.0 (built 17 Dec 2026; running on Yeates since 17 Dec 2026, installed by upload; GitHub release still to do)
- **What it holds:** the shared parts of `yeates-core` 1.4.1:
  - the website connection and Preview
  - roles
  - enquiries, including the private `enquiry` type
  - email through Brevo
  - Website performance
  - a GitHub-release updater copied from IC Menu Manager
- **Per-site filters:** `ic_core_url_bases`, `ic_core_revalidate_types`, `ic_core_enquiry_fields`, `ic_core_enquiry_list_columns`, `ic_core_enquiry_namespace`, `ic_core_roles`, `ic_core_settings_page`.
- **Moving a site onto it:**
  - it reads the old `YEATES_*` wp-config names
  - it stands by while the old all-in-one plugin is active
- **Order matters:** with an old all-in-one site plugin, switch that on first and IC Site Core second. Switching on an old plugin while IC Site Core is fully running crashes that activation, because both hold the same functions.
- **Done when:**
  - Yeates runs on it, with a slim Yeates site plugin, and nothing changes for the clinic
  - saving a page refreshes the site
  - Preview opens a draft
  - a test enquiry arrives
  - Website performance shows figures
