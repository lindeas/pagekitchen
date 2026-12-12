# Downstream sync runbook (template)

Copy this file into a downstream repository and replace the placeholders.
Rename it after the deployment — e.g. `docs/mysite-sync.md` — and name the
companion script the same way (`mysite-sync.sh`) so the pair is obviously
product-owned. It records the routine for pulling PageKitchen core updates
into a product repo without losing product work.

## Remotes

| Remote     | URL                     | Role                |
|------------|-------------------------|---------------------|
| `origin`   | `<downstream-repo-url>` | the product repo    |
| `upstream` | `<pagekitchen-repo-url>`| PageKitchen core    |

Set up once after cloning PageKitchen:

```bash
git remote rename origin upstream
git remote add origin <downstream-repo-url>
git push -u origin main
```

## Routine upgrade

Three example scripts cover the combinations of source and git involvement.
Copy each to the downstream repo root and rename it by replacing `downstream`
in the file name with the deployment name (and dropping `.example`). No edits
inside are needed — everything is derived from the file name.

| Example script                       | What it does                         |
|--------------------------------------|--------------------------------------|
| `downstream-sync.sh.example`         | merge from the server, test, push    |
| `downstream-sync-local.sh.example`   | merge from a local checkout, no push |
| `downstream-overlay-core.sh.example` | copy core files for preview, no git  |

The sync script runs the clean-tree check, fetch, merge, conflict
auto-resolution, tests, and push. The sync-local script is a thin wrapper
that sources the merge from a sibling PageKitchen checkout (`PK_PATH`
overrides) and never pushes; it needs the changes committed upstream because
git fetch only sees commits. The overlay script rsyncs upstream-owned files
over the working tree with no git operations at all — even uncommitted
upstream edits go live in the preview, and the overlaid files must never be
committed downstream. The manual steps below remain for when the scripts
cannot finish safely.

Run upgrades in a development checkout, never on the live site:

```bash
cd <product-checkout>
git status                  # commit or stash first — uncommitted edits block merges
git fetch upstream
git merge upstream/main     # brings new core code into product history
php tests/run.php           # verify
git push origin main        # origin now carries product work + new core
```

Then on the live site:

```bash
git pull                    # ordinary pull from origin only
```

Live deployments never fetch `upstream` directly — the merge is resolved
once in development and deployed like any other change.

## Conflict playbook

Conflicts should only ever appear in `content/` — the only path both sides
write. A conflict in `app/`, `tests/`, `scripts/`, or `config/routes.php`
means upstream-owned code was touched downstream; resolve with `--theirs`
and re-do the change upstream-first in the PageKitchen repo.

### modify/delete on deleted upstream pages

Upstream edited a page the product deleted. Keep it deleted:

```bash
git rm content/pages/<file>.md
```

This recurs whenever upstream touches a deleted page — same one-line
resolution. To keep an upstream page hidden but synced instead, restore it
and set `status: draft` in its frontmatter: drafts return 404 and stay out
of the sitemap while merging cleanly.

### content conflicts on product pages

Both sides changed a file the product owns. Keep the product version:

```bash
git checkout --ours content/pages/<file>.md
git add content/pages/<file>.md
```

Then `git commit` the merge and `git push origin main`.

## Escape hatches

- `git merge --abort` — undo a merge before committing.
- `git log --oneline upstream/main ^main` — preview what upstream brings.
- Never `git push` to `upstream` from a product checkout; core changes are
  made in the PageKitchen repo and come back through the merge.

## Ownership reminder

Downstream edits belong only in: `content/`, `config/*.conf.php`
(gitignored), `config/redirects.php`, product themes, product-prefixed
plugins, product assets, and the product's own docs/tests. Everything else
is upstream-owned — upstream wins, and merges stay clean as long as it is
never edited downstream. See `docs/downstream-development.md` for the full
ownership boundary.
