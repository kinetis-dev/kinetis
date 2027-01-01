# Monorepo tooling

Most of these commands are driven by `packages.manifest.json` (repo
root), the canonical source of truth for every `packages/*/composer.json`;
`version-policy.php` is the rule they share.

- `version-policy.php`: the one version-transition rule, required by
  the generator and the validator so the two can't disagree. Kinetis stays
  on `1.x` through incubation: a version moves exactly one step, either
  `1.m.p -> 1.m.(p+1)` or `1.m.p -> 1.(m+1).0`, a new package starts at
  `1.0.0`, and a major or a skipped version is refused. Skipping is
  refused because the release pipeline tags what the manifest says: a
  version nothing ever set is a version nothing ever tags.
- `generate-composer.php`: generates each package's `composer.json`
  from the manifest. Four usages: default (writes every package),
  `--check` (regenerates in memory, diffs, never writes, and is what CI runs),
  the version modes `--bump`/`--set-version`, which write one or more
  packages' `version` field and nothing else, and `--release`/
  `--release-write`, which resolve sibling requirements to published
  version constraints instead of path repositories.
- `validate-manifest.php`: the checks CI runs on every PR and push to
  `main`, namely manifest schema, cycle detection, cross-manifest version
  consistency, generated-file drift, version-bump completeness (manifest
  entries), content-bump completeness (a change to any of a package's
  own tracked files (its root `composer.lock` excepted) requires a
  version bump, since an unbumped version means the release pipeline
  never tags the new content and the split repo silently stays on the
  old tag), and workflow coverage: every package needs a `ci.yml` and an
  `infection.yml` job, and every job in those two must map back to a
  package. Absences are named in `INFECTION_EXEMPT`/`WORKFLOW_ONLY` with
  a reason, so one is a decision rather than an oversight. The same check
  requires `sonarqube.yml`'s coverage loop and `sonar-project.properties`'
  `reportPaths` to name the same packages: a package in one but not the
  other writes a report nobody reads, and shows as 0% covered while its
  tests pass. One further check holds `packages/skeleton/.gitattributes`
  to one exact content: the skeleton is installed as a dist archive, so
  that file decides what a generated application contains, and an
  `export-ignore` reaching `tests/`, `phpunit.xml` or `phpstan.neon`
  would hand the user a project with no test suite and no static
  analysis. The validator compares the whole file rather than looking
  for entries, because every way of losing a path is a different
  pattern. A package whose `phpstan.neon` registers any
  `Kinetis\Linting` rule must register every rule in the manifest's
  `defaults.phpstanRules`, so a new rule reaches every package analysed
  with the framework's rules. It also owns the two history reads the
  version and content checks need: the comparison base, and the
  file-level diff against it.
- `validate-docs-catalogue.php`: checks `docs/_extra/catalogue.json`,
  the page list `kinetis/mcp-docs` serves, for its schema, that every path
  is an existing page under `docs/` listed once, that every top-level
  `docs/*.md` page is listed, and that every `package` is a manifest
  package. Monorepo Validate runs it on every PR and push to `main`.
- `check-psalm-taint.php`: proves Psalm's taint analysis sees the
  `@psalm-taint-sink` annotations on Kinetis's own SQL entry points and
  `HtmlResponse::create()`. Each file in `psalm-taint/planted/` passes
  a request value, from `$_GET` or a PSR-7 request, into one sink; the
  check runs `psalm --taint-analysis` over them and fails unless every
  file reports exactly its expected issue at that sink, and `safe.php`,
  which binds, casts, escapes or passes values through the structured
  API, reports nothing. A new sink gets a planted file and an entry in
  `PSALM_TAINT_EXPECTED`. CI runs it in the `tools` leg.
- `release-plan.php`: computes which packages this round has to look
  at, read-only and unauthenticated. A package is a candidate when its
  version changed since the comparison base, or when its split
  repository does not yet carry the current version as a finished
  release: no tag, no main branch, or a main branch pointing somewhere
  other than the tagged commit. Each candidate is reported with two
  problems answered: whether the siblings it requires are tagged on
  their own split repos, and whether its version is the next one its
  repository may publish (one step above the highest version already
  tagged there, or `1.0.0` when it has none). Every fact it needs it
  either establishes or fails on: a ref lookup that can't reach its
  remote, a comparison base it can't read, or a dependency graph with no
  total order all end the run rather than producing a plan that leaves
  work out.
- `release-gate.php`: decides whether the exact commit being released
  passed CI, Integration, Infection, SonarQube Cloud, Semgrep and
  Monorepo Validate, every workflow that judges the package content a
  round tags. It accepts a run as evidence only when it is a push to
  `main`, at that exact head SHA, of one of those workflow *files*,
  identified by the path GitHub reports, since a display name is
  whatever the workflow's `name:` field said at the time. A merged pull
  request's own runs sit at the same head SHA and answer for none of
  them. Deploy Docs publishes the documentation site and is not required;
  Release is the workflow the gate runs inside. Waiting is bounded, and
  every state that is not a proven success ends the run.
- `release-publish.php`: the publication itself, and the only tool that
  writes anything outside this repository. For each candidate in plan
  order it stages that package's release-mode `composer.json` and drops
  its tracked `composer.lock` as one commit in the runner's own
  disposable checkout, splits `packages/<key>` out of that commit with
  `git subtree split`, and updates the split repository's `main` and its
  `v<version>` tag in a single atomic push. It then tags this repository
  as `<key>/v<version>` at the monorepo commit the release was split
  from (also when the split repository was already published, so a
  rerun finishes a round that stopped between the two) and fails when
  that tag already names another commit. Every synthetic commit is
  authored and dated by the monorepo commit being released, so one
  source commit and one plan always describe the same split commits: a
  repository already carrying both refs at this round's split commit is
  skipped, and a round interrupted partway is finished by a rerun rather
  than offered a second commit for a published version. `main` is
  written under a lease naming the commit the round read for it, so a
  branch that moved in between fails the push instead of being
  overwritten; the tag is never forced, and a tag already naming
  different content fails the run and is repaired by hand. Nothing is
  published unless the commit being split is still this repository's
  `main`, so a workflow rerun of a superseded commit cannot move a split
  repository backwards.

See "Cutting a release" in `docs/appendix-contributing.md` for how the
three release tools fit together.

Never hand-edit a `packages/*/composer.json` directly for anything the
manifest controls (`require`, `require-dev`, `autoload`, `bin`, ...):
the next `generate-composer.php` run silently overwrites it, and CI's
drift check fails if the manifest and the committed file disagree. Fix
it in the manifest instead.

## Editing a package's dependencies: the full flow

Step by step, from the manifest edit to the commit:

1. Edit `packages.manifest.json`: change whatever `require`/
   `requires`/`requiresDev`/`conflict`/etc. entry needs to change.
   `conflict` and `replace` are ordinary Composer package-name =>
   constraint maps, copied unchanged into development and release
   metadata. `php` overrides `defaults.phpVersion` for one package.
2. **Bump that package's `version` field in the same edit.** Required
   whenever any other field in its manifest entry changes, enforced
   by `validate-manifest.php`'s version-bump-completeness check, which
   fails a PR that changes a dependency without also bumping the
   version. Pick the size from the version policy in
   `docs/appendix-contributing.md`.
3. Regenerate:
   ```sh
   docker run --rm -v "$PWD":/app -w /app php:8.5.14-cli-alpine php tools/generate-composer.php
   ```
   Writes every package's `composer.json`: only the ones you actually
   touched will show a diff.
4. Refresh the lock file with a **scoped** `composer update`, never a
   bare one, which would drag in unrelated version bumps across the
   whole dependency tree. Name every package the manifest now lists
   for the changed package, both `require` and `require-dev`:
   ```sh
   docker run --rm -v "$PWD":/app -w /app/packages/<name> composer:2.11 update <name1> <name2> ... --with-all-dependencies
   ```
   Pass the package's *entire* current dependency list, not just what
   changed: unchanged entries are a harmless no-op, and anything that
   did change gets resolved jointly and correctly rather than as
   separate, possibly-inconsistent updates.
5. Validate the lock matches:
   ```sh
   docker run --rm -v "$PWD":/app -w /app/packages/<name> composer:2.11 validate --strict
   ```
   Composer shells out to git to resolve a `path` repository's version.
   Where the container's user doesn't own the checkout, git refuses and
   steps 4 and 5 fail on "detected dubious ownership": add
   `-e GIT_CONFIG_COUNT=1 -e GIT_CONFIG_KEY_0=safe.directory
   -e GIT_CONFIG_VALUE_0='*'`, which is what `ci.yml` passes.
6. Run the package's own PHPStan/PHPUnit to confirm nothing broke.
7. Commit the manifest edit + the regenerated `composer.json` + the
   updated `composer.lock` together, as one diff.

## Checking your work before pushing

```sh
docker run --rm -e GIT_CONFIG_COUNT=1 -e GIT_CONFIG_KEY_0=safe.directory -e GIT_CONFIG_VALUE_0='*' \
  -v "$PWD":/app -w /app php:8.5.14-cli-alpine sh -c \
  "apk add --no-cache git >/dev/null 2>&1 && php tools/validate-manifest.php"
```

Runs every check locally: the exact same thing CI runs. `git`
needs installing inside the container every time; the base
`php:8.5.14-cli-alpine` image doesn't ship it (CI does the same install
step). The `GIT_CONFIG_*` triple is what keeps git from refusing a
checkout whose owner differs from the container's user.

Add `--base=<ref>` to compare against something other than the previous
commit. A feature branch wants its merge base with `main`, so the whole
branch is judged as one change:

```sh
BASE=$(git merge-base HEAD refs/remotes/origin/main)
docker run --rm -e GIT_CONFIG_COUNT=1 -e GIT_CONFIG_KEY_0=safe.directory -e GIT_CONFIG_VALUE_0='*' \
  -v "$PWD":/app -w /app php:8.5.14-cli-alpine sh -c \
  "apk add --no-cache git >/dev/null 2>&1 && php tools/validate-manifest.php --base=$BASE"
```

A `--base` git can't read fails the run. The version and content checks
skip on the repository's first commit, which has nothing behind it;
anything else that leaves history unreadable, a shallow checkout
included, fails.

From a linked worktree, `.git` is a file naming an absolute gitdir under
the main checkout, which one mount of the worktree does not carry: the
history reads then fail with `Could not read HEAD`. Mount that directory
at its own path as well:

```sh
COMMON=$(git rev-parse --path-format=absolute --git-common-dir)
docker run --rm -e GIT_CONFIG_COUNT=1 -e GIT_CONFIG_KEY_0=safe.directory -e GIT_CONFIG_VALUE_0='*' \
  -v "$PWD":/app -v "$COMMON":"$COMMON" -w /app php:8.5.14-cli-alpine sh -c \
  "apk add --no-cache git >/dev/null 2>&1 && php tools/validate-manifest.php --base=$BASE"
```

## Force-bumping a version with no other change

For a release where nothing else in a package's manifest entry
changed (its source code changed but not its declared dependencies):

```sh
docker run --rm -v "$PWD":/app -w /app php:8.5.14-cli-alpine php tools/generate-composer.php \
  --bump=<key>[,<key>,...]|all --minor|--patch
```

Each named package bumps *relative to its own current version*: with
`--minor`, a package at `1.4.2` moves to `1.5.0` and one at `1.1.0`
moves to `1.2.0`, rather than one identical string being forced onto
both. Those two sizes are the whole set: Kinetis stays on `1.x`
throughout incubation, so there is no major bump to ask for.

For an explicit target version instead of a relative bump:

```sh
docker run --rm -v "$PWD":/app -w /app php:8.5.14-cli-alpine php tools/generate-composer.php \
  --set-version=<key>=<version>
```

`--set-version` is a spelling of the same move, not a way around it: it
goes through `version-policy.php` exactly as `--bump` does, so anything
`--bump` can't produce it can't write (a major, a skipped patch or
minor, a downgrade, a noncanonical spelling such as `1.4.03`, or the
current version again). A rejected key leaves the manifest untouched,
including the keys named alongside it.

The whole invocation is checked before any of it runs. An unknown
option, a repeated `--bump`, `--minor` and `--patch` together, a size
flag with no `--bump`, or `--check` alongside a mode that writes: each is
refused rather than resolved to whichever reading the code reaches
first.

Either form only ever writes the `version` field(s): nothing else in
the manifest changes, which is exactly the "version-only change" case
the version-bump check always allows without further validation.

## Running the tools test suite

The suite shells out to `git` (the version and content checks compare
against a real commit, and several tests build a scratch repository, a
local remote and a real split to exercise that), which
`php:8.5.14-cli-alpine` doesn't ship. `git subtree` is its own Alpine
package alongside it, and it is the publication's splitter:

```sh
docker run --rm -e GIT_CONFIG_COUNT=1 -e GIT_CONFIG_KEY_0=safe.directory -e GIT_CONFIG_VALUE_0='*' \
  -v "$PWD":/app -w /app/tools composer:2.11 install --no-interaction --prefer-dist
docker run --rm -v "$PWD":/app -w /app/tools php:8.5.14-cli-alpine sh -c \
  "apk add --no-cache git git-subtree >/dev/null 2>&1 && git config --global safe.directory '*' && php vendor/bin/phpunit"
```

Without them the publication tests fail rather than skip: what they
prove is what git does with the commands the publication builds.

From a linked worktree this fails with `not a git repository`, for the
same reason the validator does above: add the same
`-v "$COMMON":"$COMMON"` mount.
