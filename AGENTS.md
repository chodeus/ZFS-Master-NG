# AGENTS.md

Rules for an AI coding agent that works on ZFS Master NG, and for the person who runs it. Code written by hand follows
the same rules. Where a change goes and how it is reviewed is in [CONTRIBUTING.md](CONTRIBUTING.md).

ZFS Master NG is an Unraid plugin: PHP for Unraid's web interface, JavaScript, CSS and a `.plg` manifest. It runs ZFS
commands as root on other people's pools, on Unraid 6.9.2 (PHP 7.4) up to the newest release.

## The pull request goes to `beta`

- Start your branch from `beta`, and open the pull request against `beta`. `beta` is the default branch: a fork has
  it, and GitHub offers it as the base.
- Do not open a pull request against `main`. `main` is the stable channel, and a release moves `beta` into it.
- This repository is a fork itself, and GitHub's base menu also lists the project it came from. The base repository
  must be `chodeus/ZFS-Master-NG`.

## Before you write

- Read the code you are going to change, and the code that calls it.
- Do not write an Unraid function, file, script, page field or CSS class from memory. Find it in
  [unraid/webgui](https://github.com/unraid/webgui) at tag `6.9.2` and at the newest tag, and use only what both have.
- Read the rules for the files you change in [.coderabbit.yaml](.coderabbit.yaml), under `path_instructions`. The
  review of your pull request applies them.
- Make one change. Leave the code that the change does not need as it is: no reformatting, no renaming, no tidying.
- Keep a pull request under about 400 changed lines. Split a larger change into pull requests that each work alone.

## Comments

Add a comment only where a reader would otherwise make a mistake.

- A comment is one or two lines. A docstring is one line.
- It warns about a trap, or it points to related code. It does not say what the next line does, why you chose this
  way, or what the code was before.
- No banners, no section dividers, no `TODO`.
- A longer reason goes in the pull request text, not in the code.

```php
// Bad: it says what the code says
// Loop over the datasets and read each one

// Good: it warns about a trap
// A failed zfs read is not an empty result: report it, do not show an empty pool
```

A comment, help text, label or test name that does not match the code is a bug. Check each one that you add or change.

## Code

`.coderabbit.yaml` has the rules for each path. The ones that most changes meet:

- PHP uses PHP 7.4 syntax and functions only, and also runs on PHP 8.4.
- A command goes through `runProcess()` with a list of arguments. Nothing goes through a shell.
- Validate every request value before you use it.
- A failed read is not an empty result. Report it; do not act on an empty list.
- Every CSS selector starts from a `zfsm-` class.
- Do not edit `CHANGELOG.md`, or the version, the md5, `pluginURL` and the `<CHANGES>` block in `zfs.master.plg`. A
  release writes them. `pkg_build.sh` rewrites the version and md5 too: after a local build, put that file back as it
  was.
- Write the code yourself. Do not copy code from another plugin or project.

## Tests

- A change to what the plugin does comes with a test. A bug fix comes with a test that fails without the fix.
- A test runs the plugin's real code and checks what a user would see: a page's text, a command that ran, a log line.
  It does not copy the code under test, and it does not put a stand-in in its place.
- Prove each new test: take your change out, see the test fail, put the change back.
- Tests use the fake `zfs` and `zpool` programs. A test never runs a real ZFS command.
- [tests/README.md](tests/README.md) says how to run them. Do not run the PHP test runner on an Unraid server that is
  in use: it needs a throwaway Linux environment.

## Before you open the pull request

1. Run the checks that need only `xmllint`, PHP and Node:

   ```bash
   xmllint --noout zfs.master.plg
   php .github/scripts/check-plugin-functions.test.php
   php .github/scripts/check-plugin-functions.php zfs.master
   node tests/frontend_startup_test.cjs
   ```

   `.github/workflows/ci.yml` lists every test. Run the ones for the part you changed. The PHP and Unraid jobs run in
   Docker: if you cannot run them, say so in the pull request.

2. Get a second review of the finished diff. Start a new session, or a second agent, that has not seen your work. Give
   it the diff, this file and `.coderabbit.yaml`. Do not give it your notes or your reasoning. Ask it for real
   failures only: an input or a state, and the wrong result that a user would see.

3. Reproduce each failure it reports, then fix it. If you leave one, say why in the pull request.

4. Read your whole diff once more. Take out debug output, every change that the pull request does not need, and every
   comment over two lines.

5. Fill in the pull request template, and check that the base is `beta` of `chodeus/ZFS-Master-NG`.

## The pull request

- The title starts with `fix:`, `feat:`, `docs:`, `test:` or `ci:`, then says in plain words what a user gets. A pull
  request of one commit gives that commit the same subject. The release notes start from it.
- The text says what changes and how you tested it, in a few lines.
- The commits and the text describe the change and nothing else: no tool signature, no `Co-authored-by` line for a
  tool, no link to a chat session.
