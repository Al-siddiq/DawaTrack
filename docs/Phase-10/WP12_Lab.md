# WP12 disposable lab

Use a fresh, private MySQL 8.4 instance on loopback with a dedicated test user. Never point this workflow at existing shop data. These scripts create synthetic records and change the generation of a deliberately incomplete copy. No payment provider, email, real addresses or production credentials are needed.

## Prepare once per run

1. Start with a clean checkout, PHP 8.4 with MySQLi, Composer development dependencies and built assets. Use an isolated environment with no inherited production settings. Create empty utf8mb4 databases named `dt_wp12_seed`, `dt_wp12_restore` and `dt_wp12_loss`. Use utf8mb4_unicode_ci. Limit the lab account to these databases. Set WP12_PORT, WP12_USER and WP12_PASSWORD privately. Tests use 127.0.0.1. Verify the server identity and empty schemas first.
2. Choose one seed source. Import the supplied DawaTrack_WP12_Synthetic_Seed.sql into the **empty seed** database or generate one using the commands below. Never import over existing tables. The supplied fixture has two synthetic owners without login credentials. Its test entitlements end in 2099. It contains initial balances for projection testing and no posting history. The login and password delivery flow is outside this fixture.
3. For generation only, point the isolated development checkout's default database at dt_wp12_seed. Check the database settings with the person managing the lab. CI4 4.7.3 uses -n for namespaces. Using the long option in the earlier instructions selected App too early in rehearsal.

```bash
php spark migrate -n 'CodeIgniter\Settings'
php spark migrate -n 'CodeIgniter\Shield'
php spark migrate -n App
php spark db:seed PhaseOneSeeder
php spark migrate -n App
php spark db:seed PhaseOneSeeder
php tests/phase10/mysql.php seed
```

For the remaining commands start a separate shell without CI_ENVIRONMENT overrides. The PHP test bootstrap requires testing. Use a private MySQL client login path named wp12 pointing at the same lab port as PHP. The examples use Bash. Restrict access to all generated files. The exercised databases contain synthetic device hashes and should stay private.

```bash
set -euo pipefail
umask 077
dump_lab() {
    mysqldump --login-path=wp12 --single-transaction --no-tablespaces \
        --set-gtid-purged=OFF --skip-add-drop-table --hex-blob "$@"
}
dump_lab dt_wp12_seed > seed.sql
mysql --login-path=wp12 dt_wp12_restore < seed.sql
php tests/phase10/mysql.php exercise
php tests/phase10/mysql.php check
```

Run check on the same Lagos business day as exercise. Expect 100 credit sales, 100 bills, two acknowledgements at 500 and two matching online reports. Keep all other writers disconnected. For the fault rehearsal export the same run without receipt 50. No rows need to be removed from the intact copy.

```bash
dump_lab --ignore-table=dt_wp12_restore.sync_receipts dt_wp12_restore > incomplete.sql
dump_lab --where='client_sequence<>50' dt_wp12_restore sync_receipts >> incomplete.sql
mysql --login-path=wp12 dt_wp12_loss < incomplete.sql
php tests/phase10/mysql.php loss
```

The loss test rotates the synthetic credential through DeviceService. It uses the intact run's IDs and fingerprints as the comparison source. It must preserve 99 receipts and 100 sales, require review for 50 and recognise 49. This deliberately uses fresh test key material. Real deployment must retain the original keys. Stop the disposable instance after checks. Start with fresh databases on repeats.

## Browser and regression checks

With Python Playwright and Chromium available, set CHROMIUM to the executable if necessary. Set WP10_REF to the WP10 prerequisite commit if the historical branch is unavailable.

```bash
php vendor/bin/phpunit --no-coverage
node tests/contracts/phase10-wp8.mjs
node tests/contracts/phase10-wp9.mjs
node tests/contracts/phase10-wp10.mjs
python tests/contracts/phase10_wp11_browser.py
python -B tests/phase10/origins.py
python tests/contracts/phase10_wp12_capacity.py
```

The browser peer is simulated. It measures client behaviour independently of the MySQL service run. No authenticated API traffic leaves loopback. For rollout repeat on the real web stack through authenticated HTTP including CSRF, session rotation, pilot flags and throttling. Use [the evidence register](WP12_Evidence.md) and retain results separately for each host, phone, browser and run.
