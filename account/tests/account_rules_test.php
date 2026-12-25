<?php
// Unit tests for the pure half of account/account_rules.php (no DB).
//   php account/tests/account_rules_test.php
// CLI only: this directory is served by the PHP built-in server in production.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../account_rules.php';

$failures = 0;
$checks = 0;

function check(string $name, $actual, $expected): void {
    global $failures, $checks;
    $checks++;
    if ($actual === $expected) {
        return;
    }
    $failures++;
    echo "FAIL: $name\n  expected: " . json_encode($expected) . "\n  actual:   " . json_encode($actual) . "\n";
}

function valid(array $overrides = []): array {
    return array_merge([
        'username'     => 'adi.raki',
        'password'     => 'rahasia123',
        'full_name'    => '  Adi Pratama ',
        'phone_number' => '6281234567890',
        'email'        => 'adi@email.com',
        'business_name' => 'Kopi Adi Dago',
        'app_id'       => ACCOUNT_RAKI_APP_ID,
        'app_role_id'  => 'app_role6902bbb67a429', // Owner: must be ignored
    ], $overrides);
}

// --- account status ---
check('pending Mitra blocked', accountStatusBlockMessage('pending'), 'Akun kamu masih menunggu verifikasi tim Movira.');
check('pending driver blocked', accountStatusBlockMessage('pending', true), 'Akun kamu masih menunggu persetujuan owner outlet.');
check('rejected blocked', accountStatusBlockMessage('Rejected'), 'Pendaftaran akun kamu ditolak. Hubungi admin RAKI.');
check('disabled blocked as nonaktif', accountStatusBlockMessage('disabled'), 'Akun kamu nonaktif. Hubungi admin RAKI.');
check('nonaktif detected', accountIsNonaktif('Inactive'), true);
check('verified is not nonaktif', accountIsNonaktif('verified'), false);
check('register rejects shared default password', isset(accountValidateRegistration(['username'=>'a.b','password'=>'RAKI12345','full_name'=>'A','phone_number'=>'6281234567890','email'=>'a@b.co'])['error']), true);
check('verified allowed', accountStatusBlockMessage('verified'), null);
check('NULL (existing users) allowed', accountStatusBlockMessage(null), null);
check('waiting_payment is not verified, so refused (A1-015)', accountStatusBlockMessage('waiting_payment'), 'Akun kamu belum aktif. Hubungi admin RAKI.');
check('unknown status refused (allowlist)', accountStatusBlockMessage('banned'), 'Akun kamu belum aktif. Hubungi admin RAKI.');
check('empty status (pre-registration row) allowed', accountStatusBlockMessage(''), null);

// --- phone ---
check('phone: 62 kept', accountNormalizePhone('6281234567890'), '6281234567890');
check('phone: leading 0', accountNormalizePhone('081234567890'), '6281234567890');
check('phone: +62 with spaces', accountNormalizePhone('+62 812-3456-7890'), '6281234567890');
check('phone: too short', accountNormalizePhone('62812345'), null);
check('phone: 10 digits ok', accountNormalizePhone('6281234567'), '6281234567');
check('phone: 16 digits too long', accountNormalizePhone('6281234567890123'), null);
check('phone: letters rejected', accountNormalizePhone('62812abc7890'), null);
check('phone: other country rejected', accountNormalizePhone('6581234567'), null);
check('phone variants', accountPhoneVariants('6281234567890'), ['6281234567890', '+6281234567890', '081234567890']);

// --- registration ---
$ok = accountValidateRegistration(valid());
check('valid registration', isset($ok['data']), true);
check('full_name trimmed', $ok['data']['full_name'], 'Adi Pratama');
check('role from client dropped', array_key_exists('app_role_id', $ok['data']), false);
check('phone normalized', accountValidateRegistration(valid(['phone_number' => '0812 3456 7890']))['data']['phone_number'], '6281234567890');
check('app_id defaults to RAKI', accountValidateRegistration(array_diff_key(valid(), ['app_id' => 1]))['data']['app_id'], ACCOUNT_RAKI_APP_ID);

check('uppercase username rejected', isset(accountValidateRegistration(valid(['username' => 'Adi']))['error']), true);
check('username with space rejected', isset(accountValidateRegistration(valid(['username' => 'adi raki']))['error']), true);
check('empty username rejected', accountValidateRegistration(valid(['username' => ' ']))['error'], 'Username wajib diisi.');
check('short password rejected', accountValidateRegistration(valid(['password' => '1234567']))['error'], 'Password minimal 8 karakter.');
check('8-char password ok', isset(accountValidateRegistration(valid(['password' => '12345678']))['data']), true);
check('blank full_name rejected', accountValidateRegistration(valid(['full_name' => '   ']))['error'], 'Nama lengkap wajib diisi.');
check('missing phone rejected', accountValidateRegistration(valid(['phone_number' => '']))['error'], 'Nomor HP wajib diisi.');
check('bad phone rejected', isset(accountValidateRegistration(valid(['phone_number' => '12345']))['error']), true);
check('missing email rejected', accountValidateRegistration(valid(['email' => '']))['error'], 'Email wajib diisi.');
check('bad email rejected', accountValidateRegistration(valid(['email' => 'adi@']))['error'], 'Format email tidak valid.');
check('other app rejected', accountValidateRegistration(valid(['app_id' => 'bizion']))['error'], 'App ID tidak valid.');
check('non-array body rejected', isset(accountValidateRegistration(null)['error']), true);

// --- profile update ---
$me = ['username' => 'adi.raki', 'first_name' => 'Adi', 'email' => 'adi@email.com', 'phone_number' => '081234567890', 'language' => 'id'];
$upd = fn(array $in) => accountValidateProfileUpdate($in, $me);

check('first_name alone needs no password', $upd(['first_name' => ' Budi ']), ['changes' => ['first_name' => 'Budi'], 'needs_password' => false]);
check('language alone needs no password', $upd(['language' => 'EN']), ['changes' => ['language' => 'en'], 'needs_password' => false]);
check('username needs password', $upd(['username' => 'budi.raki'])['needs_password'], true);
check('email needs password', $upd(['email' => 'budi@email.com'])['needs_password'], true);
check('phone needs password', $upd(['phone_number' => '0812 9999 8888']), ['changes' => ['phone_number' => '6281299998888'], 'needs_password' => true]);
check('same phone in another format is no change', $upd(['phone_number' => '+6281234567890'])['error'], 'Tidak ada perubahan untuk disimpan.');
check('same values are no change', $upd(['username' => 'adi.raki', 'first_name' => 'Adi'])['error'], 'Tidak ada perubahan untuk disimpan.');
check('unchanged sensitive field does not force password', $upd(['email' => 'adi@email.com', 'first_name' => 'Budi'])['needs_password'], false);
check('empty body is no change', $upd([])['error'], 'Tidak ada perubahan untuk disimpan.');
check('unknown fields ignored', $upd(['role' => 'owner', 'first_name' => 'Budi'])['changes'], ['first_name' => 'Budi']);
check('uppercase username rejected', isset($upd(['username' => 'Budi'])['error']), true);
check('bad email rejected', $upd(['email' => 'adi@'])['error'], 'Format email tidak valid.');
check('bad phone rejected', isset($upd(['phone_number' => '123'])['error']), true);
check('blank first_name rejected', $upd(['first_name' => '  '])['error'], 'Nama depan wajib diisi.');
check('language outside id/en rejected', $upd(['language' => 'fr'])['error'], "Bahasa harus 'id' atau 'en'.");
check('non-string first_name rejected', $upd(['first_name' => ['x']])['error'], 'Nama depan wajib diisi.');
check('non-array body rejected', isset(accountValidateProfileUpdate(null, $me)['error']), true);

// --- roles ---
// Roles are matched by id, never by name (A1-015).
check('Outlet grantable', accountIsGrantableRole('app_role6a2d1c8e22260'), true);
check('Abang grantable', accountIsGrantableRole('app_role6902bc0cbb991'), true);
check('Mitra/Franchise grantable', accountIsGrantableRole('app_role6902bc0633f27'), true);
check('Owner not grantable', accountIsGrantableRole('app_role6902bbb67a429'), false);
check('Customer not grantable', accountIsGrantableRole('app_role690a9cda69b46'), false);
check('a role merely NAMED like a grantable one is not grantable', accountIsGrantableRole('Outlet Admin'), false);
check('null not grantable', accountIsGrantableRole(null), false);
check('Owner is manager', accountIsManagerRole('app_role6902bbb67a429'), true);
check('Mitra is manager', accountIsManagerRole('app_role6902bc0633f27'), true);
check('Outlet is not manager', accountIsManagerRole('app_role6a2d1c8e22260'), false);
check('Abang is not manager', accountIsManagerRole('app_role6902bc0cbb991'), false);

// --- forgot password ---
check('shared password blocked', accountIsBlockedPassword('raki12345'), true);
check('shared password blocked, case and spaces', accountIsBlockedPassword('  RAKI12345 '), true);
check('other password allowed', accountIsBlockedPassword('raki123456'), false);
check('pending cannot reset', accountResetBlockReason('pending'), 'pending');
check('rejected cannot reset', accountResetBlockReason('Rejected'), 'inactive');
check('suspended cannot reset', accountResetBlockReason('suspended'), 'inactive');
check('nonaktif cannot reset', accountResetBlockReason('nonaktif'), 'inactive');
check('verified may reset', accountResetBlockReason('verified'), null);
check('legacy NULL status may reset', accountResetBlockReason(null), null);
check('tail mask shows only the last 3 digits', accountMaskPhoneTail('6281234567890'), '••••••890');
check('tail mask ignores + and spaces', accountMaskPhoneTail('+62 812 3456 7890'), '••••••890');

// Company codes and driver sign-ups.
check('code normalizes case, spaces and dashes', accountNormalizeCompanyCode(' kr7-4qx2 '), 'KR74QX2');
check('code normalize null-safe', accountNormalizeCompanyCode(null), '');
$generated = accountGenerateCompanyCode();
check('generated code length', strlen($generated), ACCOUNT_COMPANY_CODE_LENGTH);
check('generated code uses only the alphabet', preg_match('/^[' . ACCOUNT_COMPANY_CODE_ALPHABET . ']+$/', $generated) === 1, true);
$base = ['username'=>'a.b','password'=>'RAKI12345x','full_name'=>'A','phone_number'=>'6281234567890','email'=>'a@b.co','business_name'=>'Kopi A','app_id'=>ACCOUNT_RAKI_APP_ID];
check('no account_type = mitra', accountValidateRegistration($base)['data']['account_type'], 'mitra');
check('abang without code rejected', accountValidateRegistration($base + ['account_type'=>'abang'])['error'], 'Masukkan kode perusahaan dari owner outlet kamu.');
check('abang code normalized', accountValidateRegistration($base + ['account_type'=>'abang','company_code'=>'kr74-qx2m'])['data']['company_code'], 'KR74QX2M');
check('unknown account_type rejected', accountValidateRegistration($base + ['account_type'=>'owner'])['error'], 'Jenis akun tidak valid.');
check('mitra ignores company code', accountValidateRegistration($base + ['account_type'=>'mitra','company_code'=>'XX'])['data']['company_code'], '');
check('mitra business name kept', accountValidateRegistration(array_merge($base, ['business_name'=>'  Kopi Adi Dago ']))['data']['business_name'], 'Kopi Adi Dago');
check('mitra without business name rejected', accountValidateRegistration(array_merge($base, ['business_name'=>' ']))['error'], 'Nama outlet wajib diisi.');
check('mitra business name too long rejected', accountValidateRegistration(array_merge($base, ['business_name'=>str_repeat('a', 101)]))['error'], 'Nama outlet maksimal 100 karakter.');
check('abang does not need business name', isset(accountValidateRegistration(array_merge($base, ['account_type'=>'abang','company_code'=>'KR74QX2M','business_name'=>'']))['data']), true);
check('password over 72 bytes rejected (bcrypt would truncate it)', accountValidateRegistration(array_merge($base, ['password'=>str_repeat('a', 73)]))['error'], 'Password maksimal 72 karakter.');
check('password with quote is accepted as typed', isset(accountValidateRegistration(array_merge($base, ['password'=>"pa'ss\\word1"]))['data']), true);

check('username columns: no duplicates', count(ACCOUNT_USERNAME_COLUMNS), count(array_unique(array_map(fn($c) => implode('.', $c), ACCOUNT_USERNAME_COLUMNS))));
check('username columns: the original four are covered', array_values(array_filter(
    [['transaction', 'created_by'], ['transaction', 'created_for'], ['work_session', 'user_id'], ['bonus_payout', 'username']],
    fn($c) => !in_array($c, ACCOUNT_USERNAME_COLUMNS, true))), []);
check('username columns: log tables are not rewritten', array_values(array_filter(ACCOUNT_USERNAME_COLUMNS, fn($c) => in_array($c[0], ['log_request', 'audit_log'], true))), []);

// --- D2-031: every validation error names its field (error.field) ---
check('registration: taken-field errors carry field', accountValidateRegistration(array_merge($base, ['email'=>'bukan-email']))['field'], 'email');
check('registration: username error names username', accountValidateRegistration(array_merge($base, ['username'=>'ADI']))['field'], 'username');
check('registration: password policy error names password', accountValidateRegistration(array_merge($base, ['password'=>'pendek']))['field'], 'password');
check('profile: bad email names email', accountValidateProfileUpdate(['email'=>'x'], ['username'=>'a', 'email'=>'a@b.co', 'first_name'=>'A', 'phone_number'=>'6281234567890', 'language'=>'id'])['field'], 'email');
check('profile: no-change error has no field', array_key_exists('field', accountValidateProfileUpdate(['first_name'=>'A'], ['first_name'=>'A'])), false);

echo $failures === 0 ? "OK: $checks checks passed\n" : "\n$failures of $checks checks FAILED\n";
exit($failures === 0 ? 0 : 1);
