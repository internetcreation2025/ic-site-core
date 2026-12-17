# Local test

A throwaway WordPress on your own computer, with IC Site Core and a pretend Yeates-style site plugin (`site/test-site.php`). Google, GitHub and email are faked by `mu/ic-test.php`, so nothing leaves the computer. The test files only work on `127.0.0.1` or `localhost`.

From this folder:

```sh
npx -y @wp-playground/cli@3.1.71 server --port=9400 --php=8.3 --blueprint=blueprint.json \
  --mount="$(cd .. && pwd):/wordpress/wp-content/plugins/ic-site-core" \
  --mount="$PWD/site:/wordpress/wp-content/plugins/test-site" \
  --mount="$PWD/mu:/wordpress/wp-content/mu-plugins"
```

Then:
- `curl -sL "http://127.0.0.1:9400/?rest_route=/ic-test/v1/run"`: the checks. Expect `"warnings": []`. (`-L` because a fresh site answers its first visit with a redirect.) Each check is named in the result: refresh calls, preview and view links, roles, an enquiry at `yeates/v1`, the email page, Website performance, and an update offer (9.9.9).
- `…/ic-test/v1/standby&on=1`, then `run`: the plugin should stand by, with a notice for admins. Set `on=0` afterwards.
- `http://127.0.0.1:9400/?ic_test_login=1` signs the browser in as admin, to look at the screens.
