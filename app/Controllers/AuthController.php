<?php
namespace App\Controllers;

use App\Services\AuditService;

class AuthController
{
    private const WINDOW_MIN = 15;     // lockout window
    private const MAX_PER_EMAIL = 5;   // failed attempts per account in the window
    private const MAX_PER_IP = 20;     // failed attempts per IP in the window

    // ---- login / logout ---------------------------------------------------------
    public function index(): void
    {
        if (!empty($_SESSION['user_id'])) redirect('/');
        if ($this->needsSetup()) redirect('/setup');
        view('auth/login');
    }

    public function login(): void
    {
        if ($this->needsSetup()) redirect('/setup');
        $ip = client_ip();
        $email = strtolower(trim((string)input('email')));

        if ($wait = $this->lockedFor($ip, $email)) {
            AuditService::log('login.blocked', 'user', null, 'rate limited: ' . mb_substr($email, 0, 150));
            flash('danger', "Too many failed attempts. Try again in $wait minute(s).");
            redirect('/login');
        }

        $st = db()->prepare('SELECT u.*, r.name AS role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.email=?');
        $st->execute([$email]);
        $u = $st->fetch();

        // Always run a hash verification so response time doesn't reveal whether the email exists.
        $hash = $u['password'] ?? '$2y$10$eyV4VGXQZX1jWqnSG/Vk8ecghCxqbHg4VmXqG.RM0OEgvfmArPwk6'; // valid dummy hash: equalises timing for unknown emails
        $ok = password_verify((string)input('password'), $hash) && $u && $u['status'] === 'active';

        if (!$ok) {
            $this->recordAttempt($ip, $email, false);
            AuditService::log('login.failed', 'user', $u ? (int)$u['id'] : null, 'email: ' . mb_substr($email, 0, 150) . ($u && $u['status'] !== 'active' ? ' (deactivated)' : ''));
            // Same message for wrong password, unknown email and deactivated account.
            flash('danger', 'Invalid email or password.');
            redirect('/login');
        }

        $this->recordAttempt($ip, $email, true);
        db()->prepare('DELETE FROM login_attempts WHERE email=? AND success=0')->execute([$email]);

        session_regenerate_id(true); // new session id after authentication (prevents session fixation)
        $_SESSION = [
            'user_id' => (int)$u['id'], 'name' => $u['name'], 'role' => $u['role'],
            'login_at' => time(), 'last_activity' => time(), 'ua' => hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? ''),
        ];
        if (password_needs_rehash($u['password'], PASSWORD_DEFAULT)) {
            db()->prepare('UPDATE users SET password=? WHERE id=?')->execute([password_hash((string)input('password'), PASSWORD_DEFAULT), $u['id']]);
        }
        db()->prepare("UPDATE users SET last_login=NOW(), last_login_ip=?, last_seen_at=NOW(), presence='online' WHERE id=?")->execute([$ip, $u['id']]);
        AuditService::log('login', 'user', (int)$u['id']);
        redirect('/');
    }

    public function logout(): void
    {
        if ($u = auth_user()) {
            db()->prepare("UPDATE users SET presence='offline' WHERE id=?")->execute([$u['id']]);
            AuditService::log('logout', 'user', $u['id']);
        }
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
        session_start();
        flash('success', 'You have been signed out.');
        redirect('/login');
    }

    // ---- first-run Super Admin setup ---------------------------------------------
    /**
     * Available only while no Super Admin exists. Protected by a one-time key written to storage/setup.key
     * by `php database/migrate.php`, so only someone with access to the server can claim the system.
     * There is no default account and no default password.
     */
    public function setupForm(): void
    {
        if (!$this->needsSetup()) abort(404);
        view('auth/setup', ['hasKey' => self::setupKey() !== '']);
    }

    public function setupSave(): void
    {
        if (!$this->needsSetup()) abort(404);
        $ip = client_ip();
        if ($this->lockedFor($ip, '__setup__')) { flash('danger', 'Too many attempts. Wait a few minutes and try again.'); redirect('/setup'); }

        $key = self::setupKey();
        if ($key === '' || !hash_equals($key, trim((string)input('setup_key')))) {
            $this->recordAttempt($ip, '__setup__', false);
            flash('danger', $key === '' ? 'No setup key found. Run “php database/migrate.php” on the server, or set SETUP_KEY (16+ characters) in .env.' : 'The setup key is incorrect.');
            redirect('/setup');
        }

        $name = trim((string)input('name'));
        $email = strtolower(trim((string)input('email')));
        $pw = (string)input('password');
        $err = null;
        if ($name === '') $err = 'Enter your name.';
        elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) $err = 'Enter a valid email address.';
        elseif ($pw !== (string)input('password2')) $err = 'The two passwords do not match.';
        else $err = password_problem($pw, $email);
        if ($err) { flash('danger', $err); redirect('/setup'); }

        // Atomic: only inserts if there is still no Super Admin (two simultaneous setups cannot both win).
        $st = db()->prepare("INSERT INTO users (name,email,password,role_id,status,password_changed_at)
                             SELECT ?,?,?,(SELECT id FROM roles WHERE name='super_admin'),'active',NOW() FROM DUAL
                             WHERE NOT EXISTS (SELECT 1 FROM users x JOIN roles xr ON xr.id=x.role_id WHERE xr.name='super_admin')");
        $st->execute([mb_substr($name, 0, 100), $email, password_hash($pw, PASSWORD_DEFAULT)]);
        if ($st->rowCount() !== 1) abort(404);

        @unlink(self::keyFile()); // single use (a SETUP_KEY in .env stops working as well, because /setup is closed once a Super Admin exists)
        AuditService::log('setup.complete', 'user', (int)db()->lastInsertId(), "super admin $email created");
        flash('success', 'Super Admin created. Sign in to continue.');
        redirect('/login');
    }

    /** One-time setup key: storage/setup.key (created by database/migrate.php) or, on hosts without a terminal, SETUP_KEY (16+ chars) in .env. */
    public static function setupKey(): string
    {
        if (is_file(self::keyFile())) return trim((string)file_get_contents(self::keyFile()));
        $e = (string)env('SETUP_KEY', '');
        return strlen($e) >= 16 ? $e : '';
    }

    public static function keyFile(): string { return __DIR__ . '/../../storage/setup.key'; }

    private function needsSetup(): bool
    {
        return (int)db()->query("SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE r.name='super_admin'")->fetchColumn() === 0;
    }

    // ---- my account ---------------------------------------------------------------
    public function settings(): void
    {
        $st = db()->prepare('SELECT u.email,r.name AS role,u.last_login AS last_login_at,u.last_login_ip,u.password_changed_at,u.must_change_password FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?');
        $st->execute([auth_user()['id']]);
        view('settings/index', ['title' => 'My profile', 'active' => 'settings', 'me' => $st->fetch()]);
    }

    public function password(): void
    {
        $uid = auth_user()['id'];
        $st = db()->prepare('SELECT password,email FROM users WHERE id=?');
        $st->execute([$uid]);
        $row = $st->fetch();
        $new = (string)input('new_password');

        if (!password_verify((string)input('current_password'), $row['password'])) flash('danger', 'Current password is incorrect.');
        elseif ($new !== (string)input('new_password2')) flash('danger', 'The two new passwords do not match.');
        elseif (hash_equals((string)input('current_password'), $new)) flash('danger', 'Choose a password different from the current one.');
        elseif ($err = password_problem($new, $row['email'])) flash('danger', $err);
        else {
            db()->prepare('UPDATE users SET password=?, must_change_password=0, password_changed_at=NOW() WHERE id=?')
                ->execute([password_hash($new, PASSWORD_DEFAULT), $uid]);
            session_regenerate_id(true);
            AuditService::log('password.change', 'user', $uid, 'self-service');
            flash('success', 'Password updated.');
            redirect('/');
        }
        redirect('/settings');
    }

    // ---- throttling (stored in the database so it survives restarts and can't be reset by clearing cookies) ----
    private function recordAttempt(string $ip, string $email, bool $success): void
    {
        db()->prepare('INSERT INTO login_attempts (ip,email,success) VALUES (?,?,?)')->execute([$ip, mb_substr($email, 0, 150), $success ? 1 : 0]);
    }

    /** @return int minutes left if locked out, else 0 */
    private function lockedFor(string $ip, string $email): int
    {
        $w = self::WINDOW_MIN;
        foreach ([['ip=?', $ip, self::MAX_PER_IP], ['email=?', $email, self::MAX_PER_EMAIL]] as [$col, $val, $max]) {
            if ($col === 'email=?' && $email === '') continue;
            $st = db()->prepare("SELECT COUNT(*), MIN(created_at) FROM login_attempts WHERE $col AND success=0 AND created_at > NOW() - INTERVAL $w MINUTE");
            $st->execute([$val]);
            [$n, $first] = $st->fetch(\PDO::FETCH_NUM);
            if ((int)$n >= $max) return max(1, (int)ceil((strtotime($first) + $w * 60 - time()) / 60));
        }
        return 0;
    }
}
