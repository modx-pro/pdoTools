# Vendored Fenom patches

`pdoTools` 2.14.x bundles `fenom/fenom` **2.12.1** (pinned exactly in
`composer.json`). Fenom 2.x never received the security fixes that shipped
in Fenom 3.1.1, so the two fixes are backported here as a local patch:

- `fenom-2.12.1-security.patch` — applied to `vendor/fenom/fenom`:
  - `src/Fenom/Template.php`: `Template::commentSafe()` escapes `*/` in the
    comments written into compiled templates (template name in the header
    and tag source in `_appendCode`). Fixes CVE-2021-46433 /
    GHSA-674v-3g2w-84gx: a `*/` in a template name or tag source used to
    close the compiler's PHP comment and run the following text as PHP,
    even with `pdotools_fenom_php=0`.
  - `src/Fenom/Provider.php`: `Provider::_isInside()` requires the resolved
    template path to stay under the template directory including the
    trailing separator (a sibling like `templates_evil/` used to pass the
    plain prefix check). Applied in `_getTemplatePath()`,
    `templateExists()` and `verify()`.

## How it is applied

- `composer install` / `composer update` run `scripts/patch-fenom.php`
  (`post-install-cmd` / `post-update-cmd`). The script is idempotent: it
  skips work when both markers are present, fails loudly on a partially
  patched tree, and requires the `patch` command (Linux/macOS; on Windows
  apply the patch manually after `composer install --no-scripts`).
- `_build/build.prepare.php` refuses to build a transport package when
  either marker is missing, so an unpatched vendor tree cannot ship
  silently.
- Manual re-apply after restoring pristine vendor files:

  ```bash
  cd core/components/pdotools
  rm -rf vendor/fenom/fenom
  composer install          # re-applies the patch via the post hook
  # or, with an already installed pristine vendor tree:
  php scripts/patch-fenom.php
  ```

## Maintenance

- Do not widen the pin to `2.*`: context drift breaks the patch loudly,
  which is intended.
- When the 2.14.x line moves to Fenom 3.x (see the separate 2.15.0 work),
  drop this patch, the post hooks and the `config.audit.ignore` entries
  for GHSA-674v-3g2w-84gx / PKSA-7k8y-pxvq-y5kc after verifying the bundled
  Fenom carries the upstream fixes.
