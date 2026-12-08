# Local browser and PHP smoke testing

Use a test database (or make a backup) rather than real student/payment data. The browser runner navigates pages and measures layout; it does not submit approvals or destructive forms. Existing page-load behaviour, such as automatic completion of past lessons, is unchanged.

## Run from the repository root in PowerShell

1. Update the feature branch and start MariaDB in XAMPP.
2. If using the PHP development server, restart it with the supplied router:
   ```powershell
   php -S localhost:3000 router.php
   ```
   Apache/XAMPP uses the proof directory's .htaccess instead; AllowOverride must permit its rules. Verify direct proof URLs return 403.
3. In a separate terminal, install the local test dependency:
   ```powershell
   npm install --no-save --package-lock=false playwright
   node tests/browser-smoke.cjs --role=admin
   ```
   Chrome opens in a separate temporary browser profile. Sign in manually, then press Enter in the terminal. Do not supply passwords to the script. Use --role=teacher, --role=student or --role=guest to repeat the checks. For an Apache subdirectory, pass --base=http://localhost/your-folder/.
4. If Chrome is not installed, run npx playwright install chromium and pass --channel=chromium.
5. Read test-results/browser-smoke/*-report.json. The optional --screenshots flag captures real page contents; screenshots may include private details, so do not commit them or share them without redacting them.

PHP syntax check from the same folder:
```powershell
Get-ChildItem -Recurse -Filter *.php -File | Where-Object { $_.FullName -notmatch '[\\/](vendor|node_modules|uploads)[\\/]' } | ForEach-Object { php -l $_.FullName }
```

## Manual workflow tests still required

Use disposable accounts and records to test these cases:
- Student request: Sunday unavailable; valid course and duration; duplicate submission.
- Teacher authorization: pending, approved, rejected and revoked permissions; availability windows and multiple recurring dates.
- Request approval: teacher clash, student clash, out-of-hours, unavailable teacher, successful atomic scheduling and monthly fee creation.
- Transactions: student cannot see another student's proof; teacher cannot see student payment proof; only assigned teacher can approve commission; direct proof URL denied. Upload matching image/PDF, then try a mismatched extension. Preserve approved payment proofs.
- Studio: lock bypass via direct URL, each difficulty and game result, pause/resume/restart, chord input, MIDI playback, private MIDI, song leaderboard track selection.
- All roles: desktop/mobile and light/dark; keyboard navigation, dialog cancellation, focus visibility.

## Private proof files

Keep existing uploads in uploads/proofs; do not delete them. Use the authenticated view_proof.php endpoint for viewing. Apache must honor the deny rule. The built-in PHP server does not honor .htaccess; use router.php as shown. On other web servers configure an equivalent deny rule. For production, move private storage outside the public webroot as a separate deployment task. PDF proofs are served as downloads.

This smoke runner does not constitute a complete security audit, accessibility certification, or automated end-to-end test suite.
