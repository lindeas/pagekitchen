# Versioning

PageKitchen follows semantic versioning with a deliberately conservative
cadence. Version numbers are cheap to print and expensive to mean something,
so they move slowly: most releases bump only the last number.

A version is `MAJOR.MINOR.PATCH`, tagged in git as `vMAJOR.MINOR.PATCH`.
The first release is `v0.0.1`.

## What each number means

| Number  | Bumps for                                          | Expected frequency        |
|---------|----------------------------------------------------|---------------------------|
| PATCH   | fixes, docs, tests, refactors, small features      | most releases             |
| MINOR   | significant new capability                         | rare, deliberate decision |
| MAJOR   | breaking change to a documented contract           | almost never              |

The numbers reset as usual: a minor bump zeroes the patch, a major bump
zeroes both.

## The strict rules

1. **PATCH is the default.** Every release is a patch release unless the
   maintainer consciously decides it qualifies for more. Bug fixes, security
   fixes, documentation, tests, internal refactors, performance work, and
   small additive features — a new config key with a safe default, a new
   hook, a new optional plugin — are all patch releases.

2. **MINOR requires significant new capability.** A new bundled plugin, a
   new core subsystem, a new hook family, or a substantially expanded API
   surface — something that changes what downstream products can build, not
   just how well the existing things work. If the release notes cannot name
   the capability in one sentence, it is not a minor release. While the
   project is in `0.x`, a breaking change that cannot be avoided also bumps
   MINOR and must be documented in the release notes as breaking — the major
   number does not move before 1.0.0.

3. **MAJOR is reserved for breaking a documented contract after stability
   is declared.** Removing or renaming a hook, changing a config shape,
   breaking the plugin or theme contract, altering routing behavior in a way
   downstream cannot absorb without edits. The `1.0.0` release itself is a
   major event: it declares the public contract stable, and from that point
   every breaking change bumps MAJOR. Before it, the major number stays `0`.

4. **One version covers a batch, never a commit.** Versions are not bumped
   per commit or per merge. Work accumulates on `main`, and a release tags
   a coherent, verified state. There is no fixed schedule — a release happens
   when the accumulated work is worth publishing, small or large.

5. **Every release is verified before tagging.** `php tests/run.php` and the
   PHP lint sweep must pass on the exact commit being tagged. No exceptions.

6. **The maintainer decides the level at release time.** Contributors never
   decide version numbers, never propose them in commit messages, and never
   tag. The level is chosen when the release is made, by looking at what the
   whole batch does — not by what any single change wanted.

## Proposing and evaluating

The decision is always the maintainer's, but the analysis legwork can be
delegated. When a release is due, the maintainer may ask for a release
assessment — from a co-maintainer or an agent — and the assessment is input,
never a decision:

- The assessment inventories the batch since the last tag: every merged
  change classified as fix, addition, or contract change.
- It names any candidate for minor — a significant new capability, in one
  sentence each — and any breaking change, with the downstream migration
  impact. If nothing qualifies, it says "patch" and why in one line.
- It never creates tags, never edits files, never commits anything. It is a
  recommendation delivered to the maintainer, full stop.

The maintainer evaluates the assessment against the strict rules above —
in particular the capability test: if the release notes cannot name the new
capability in one sentence, the release is a patch. When in doubt, the lower
number wins. That bias is deliberate: a patch release that deserved to be
minor costs nothing, while an inflated minor teaches everyone that the
numbers mean less.

## Release procedure

```bash
# 1. Everything for the release is committed; the tree is clean.
git status

# 2. Verify the exact commit being tagged.
php tests/run.php
find app plugins public_html scripts tests config -name '*.php' -print0 | xargs -0 -n1 php -l

# 3. Tag the release. The annotation is one line naming the release;
#    for minor releases it names the new capability.
git tag -a v0.0.2 -m "v0.0.2 — short summary"

# 4. Push the branch and the tag together.
git push origin main --tags

# 5. Create the GitHub release for the tag. The notes list what changed
#    in plain language, grouped as: added, fixed, changed, breaking.
```

Release notes are written for operators and downstream maintainers, not as
a commit log: what changed in behavior, what needs configuration attention,
what downstream must do when updating. Patch releases with only internal
changes say so in one sentence rather than inventing detail.

## What versions are not

- Not marketing. A large amount of work in one release is still a patch
  release if the work is fixes and small additions.
- Not a per-commit counter. The number says nothing about how much work
  happened since the last release.
- Not downstream-facing obligations. Downstream products merge `main` through
  the sync procedure and are not required to track version numbers; the tags
  exist so that a specific known state can be named, reproduced, and
  discussed in issue reports.
