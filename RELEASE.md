# Release checklist

How to release a new version of the plugin to WordPress.org (SVN) and GitHub.

## 1. Before the release

- [ ] All changes are merged to `master` and the PR is approved.
- [ ] Version is the same in all three places:
      `moneyspace_payment_gateway.php` (` * Version:`), `readme.txt` (`Stable tag:`) and `package.json`.
- [ ] Changelog entry with the release date in `readme.txt`, `changelog.txt` and `readme.md`.
      Public repository: describe security fixes in neutral terms until the release is out.
- [ ] Security fixes reported by someone: credit them in the changelog of all three files, in the
      release commit itself (not earlier: the repository is public). Use the name they agreed to, e.g.
      `* Security: <what was fixed>. Reported by <name>`.
- [ ] `WC tested up to` / `Tested up to` match the versions you tested.
- [ ] Smoke tests pass in all storage modes (local Docker store only):

      tests/smoke/run.sh

- [ ] Manual tests against the real MoneySpace API on a store with HPOS **and** compatibility mode enabled:
  - [ ] Card: one real payment ends in the configured success status.
  - [ ] QR PromptPay: one real payment; one QR left to expire is cancelled.
  - [ ] Monthly installments: the MoneySpace page shows the bank and term you selected.
  - [ ] TrueMoney Wallet: wrong OTP → resend → correct OTP; reloading the OTP page does not send a new SMS.
- [ ] Tag the release in git: `git tag v<version> && git push origin v<version>`.

## 2. WordPress.org (SVN)

`scripts/svn-release.sh` prepares the SVN working copy but does **not** commit:

    scripts/svn-release.sh <version> [svn-dir]     # svn-dir defaults to ../money-space-svn

It checks the version, exports the committed files (`git archive`, so `export-ignore` paths are left out),
builds the block JS (`assets/js/frontend/*.js` is not in git), syncs SVN `trunk`, runs `svn add` / `svn rm`
for new and removed files, and copies `trunk` to `tags/<version>`.

Not shipped to WordPress.org: `tests/`, `scripts/`, `RELEASE.md`, `SECURITY.md`, `webpack.config.js`,
`yarn.lock`, dot files.

Then review and commit:

- [ ] `svn status ../money-space-svn/trunk`: every file the release removed or renamed shows `D`,
      new files show `A`. Files that are only deleted in git are **not** removed from stores unless they
      are deleted in SVN.
- [ ] `assets/js/frontend/` contains `blocks-ms-*.js` for all four payment methods and `moneyspace-notice-clearing.js`.
- [ ] `svn commit ../money-space-svn -m "Release <version>"`
- [ ] Check https://wordpress.org/plugins/money-space/ shows the new version, and update a test store from
      the WordPress.org package (not from git).

### 3.2.0 only

3.2.0 renames most PHP files and removes old code. A test run of the script against SVN trunk (3.1.4) showed
26 deletions, 31 additions and 14 modifications (a deleted directory counts once). The list must include:

- `D` `includes/moneyspace_payment.js`, `includes/js/installment.js`, `includes/libs/vue@2/` (legacy code
  removed to reduce PCI scope: it must not stay on stores);
- `D` the old file names: `MNS_Bootstrapper.php`, `includes/MNS_*.class.php`, `includes/ms_log.php`,
  `router/{cancel,check-payment,info,processpayment,webhook}.php`,
  `payment-gateway/class-woocommerce-moneyspace-payment-gateway*.php`, `templates/qrnone/*_*.php`;
- `A` `mns-bootstrapper.php`, `includes/class-*.php`, `includes/jwt.php`, `router/class-mns-*.php`,
  `payment-gateway/class-mns-payment-gateway*.php`, `payment-gateway/trait-mns-payment-gateway-common.php`,
  `assets/js/frontend/blocks-ms-tmw.*`.

The empty `assets/css/` and `languages/` directories on trunk are also deleted; nothing uses them.

Stores that copy the new files over the old folder (FTP) instead of updating from wp-admin keep the old
files; 3.2.0 deletes them once on load (`moneyspace_obsolete_files()` in `includes/helper.php`).

## 3. GitHub

- [ ] Push `master` and the tag to the GitHub mirror.
- [ ] Create a GitHub release for the tag with the changelog entry.
- [ ] Private vulnerability reporting is enabled (Settings → Code security), as `SECURITY.md` points to it.

## 4. After the release

- [ ] Security fixes: tell the reporter the fixed version and credit them as agreed.
- [ ] Watch support requests and order notes for payment problems in the first days.
