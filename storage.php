<?php

/**
 * Jeton technique optionnel (scripts, cron) : uniquement via la variable d'environnement.
 * Plus de valeur par défaut — l'ancien jeton était public dans back-office.html.
 */
function castaneas_admin_token() {
    $token = getenv('CASTANEAS_ADMIN_TOKEN');

    return is_string($token) ? trim($token) : '';
}

const CASTANEAS_ADMIN_SESSION_NAME = 'castaneas_admin';
const CASTANEAS_ADMIN_SESSION_TTL = 12 * 3600;

function castaneas_admin_session_open(array $options = []) {
    session_name(CASTANEAS_ADMIN_SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    // Le nettoyage PHP par défaut efface une session au bout de 24 min sans écriture : la session
    // admin (seulement relue) disparaissait en cours de travail. Dossier dédié, hors du site public,
    // nettoyé uniquement après la durée de session admin.
    $dir = getenv('CASTANEAS_SESSION_DIR') ?: dirname(__DIR__) . DIRECTORY_SEPARATOR . 'castaneas-sessions';
    if ((is_dir($dir) || @mkdir($dir, 0700, true)) && is_writable($dir)) {
        session_save_path($dir);
    }
    ini_set('session.gc_maxlifetime', (string) CASTANEAS_ADMIN_SESSION_TTL);

    return session_start($options);
}

/** Administrateur connecté (session serveur), ou null. */
function castaneas_admin_current() {
    static $resolved = false;
    static $admin = null;
    if ($resolved) {
        return $admin;
    }
    $resolved = true;

    if (empty($_COOKIE[CASTANEAS_ADMIN_SESSION_NAME])) {
        return null;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        if (session_name() !== CASTANEAS_ADMIN_SESSION_NAME) {
            return null;
        }
        $data = $_SESSION['castaneas_admin'] ?? null;
    } else {
        castaneas_admin_session_open(['read_and_close' => true]);
        $data = $_SESSION['castaneas_admin'] ?? null;
    }

    if (!is_array($data) || empty($data['username']) || (time() - (int) ($data['loginAt'] ?? 0)) > CASTANEAS_ADMIN_SESSION_TTL) {
        return null;
    }

    return $admin = $data;
}

/**
 * Autorise une requête d'administration :
 * - session admin ouverte via admin-auth.php + en-tête X-Castaneas-Admin (bloque les requêtes cross-site),
 * - ou jeton technique CASTANEAS_ADMIN_TOKEN s'il est configuré sur le serveur.
 */
function castaneas_admin_authorized() {
    $expected = castaneas_admin_token();
    $provided = trim((string) ($_SERVER['HTTP_X_ADMIN_TOKEN'] ?? ''));
    if ($expected !== '' && $provided !== '' && hash_equals($expected, $provided)) {
        return true;
    }

    return ($_SERVER['HTTP_X_CASTANEAS_ADMIN'] ?? '') === '1' && castaneas_admin_current() !== null;
}

/** Comptes admin enregistrés (mot de passe = sha256(motdepasse + ':castaneas_admin'), format du back-office). */
function castaneas_admin_accounts() {
    $raw = castaneas_storage_read_raw('admin_accounts');
    $accounts = $raw ? json_decode($raw, true) : [];

    return is_array($accounts) ? array_values(array_filter($accounts, 'is_array')) : [];
}

function castaneas_admin_password_hash($password) {
    return hash('sha256', (string) $password . ':castaneas_admin');
}

function castaneas_allowed_keys() {
    return ['products', 'categories', 'orders', 'recipes', 'homepage', 'packagings', 'promo_codes', 'blog_posts', 'blog_categories', 'billing_settings', 'admin_accounts'];
}

function castaneas_storage_bool_env($value) {
    if (is_bool($value)) {
        return $value;
    }

    $value = strtolower(trim((string) $value));

    return in_array($value, ['1', 'true', 'yes', 'on'], true);
}

function castaneas_storage_json_fallback_allowed() {
    $envValue = getenv('CASTANEAS_ALLOW_JSON_FALLBACK');
    if ($envValue !== false && trim((string) $envValue) !== '') {
        return castaneas_storage_bool_env($envValue);
    }

    $config = castaneas_db_config();

    return castaneas_storage_bool_env($config['allow_json_fallback'] ?? false);
}

function castaneas_storage_requires_mysql($key) {
    return in_array($key, castaneas_allowed_keys(), true) && !castaneas_storage_json_fallback_allowed();
}

function castaneas_storage_key_status($key) {
    $requiresMysql = castaneas_storage_requires_mysql($key);
    $pdo = castaneas_db();
    $jsonAvailable = castaneas_json_read_raw($key) !== null;

    $status = [
        'key' => $key,
        'requires_mysql' => $requiresMysql,
        'db_connected' => $pdo !== null,
        'json_available' => $jsonAvailable,
        'backend' => $pdo ? 'mysql' : ($jsonAvailable ? 'json' : 'missing'),
        'error' => null,
    ];

    if ($requiresMysql && !$pdo) {
        $status['backend'] = 'unavailable';
        $status['error'] = 'MySQL required for key `' . $key . '` but connection is unavailable.';
    }

    return $status;
}

function castaneas_db_config() {
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    $config = [
        'host' => getenv('CASTANEAS_DB_HOST') ?: '',
        'port' => getenv('CASTANEAS_DB_PORT') ?: '3306',
        'name' => getenv('CASTANEAS_DB_NAME') ?: '',
        'user' => getenv('CASTANEAS_DB_USER') ?: '',
        'password' => getenv('CASTANEAS_DB_PASSWORD') ?: '',
        'charset' => getenv('CASTANEAS_DB_CHARSET') ?: 'utf8mb4',
    ];

    $configFiles = [
        dirname(__DIR__) . DIRECTORY_SEPARATOR . 'castaneas-config' . DIRECTORY_SEPARATOR . 'db-config.php',
        __DIR__ . '/db-config.local.php',
    ];

    foreach ($configFiles as $configFile) {
        if (is_file($configFile)) {
            $loaded = require $configFile;
            if (is_array($loaded)) {
                $config = array_merge($config, $loaded);
            }
        }
    }

    return $config;
}

function castaneas_db_enabled() {
    $config = castaneas_db_config();

    return extension_loaded('pdo_mysql')
        && $config['host'] !== ''
        && $config['name'] !== ''
        && $config['user'] !== '';
}

function castaneas_db_config_sources() {
    return [
        dirname(__DIR__) . DIRECTORY_SEPARATOR . 'castaneas-config' . DIRECTORY_SEPARATOR . 'db-config.php',
        __DIR__ . '/db-config.local.php',
    ];
}

function castaneas_db_config_file_found() {
    foreach (castaneas_db_config_sources() as $configFile) {
        if (is_file($configFile)) {
            return true;
        }
    }

    return false;
}

function castaneas_db() {
    static $pdo = false;
    if ($pdo !== false) {
        return $pdo;
    }

    $pdo = null;
    if (!castaneas_db_enabled()) {
        return $pdo;
    }

    $config = castaneas_db_config();

    try {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            $config['host'],
            $config['port'],
            $config['name'],
            $config['charset']
        );

        $pdo = new PDO($dsn, $config['user'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (Throwable $e) {
        $pdo = null;
    }

    return $pdo;
}

function castaneas_db_init_schema($pdo) {
    static $initialized = false;
    if ($initialized) {
        return;
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS content_store (' .
        'store_key VARCHAR(50) NOT NULL PRIMARY KEY,' .
        'payload_json LONGTEXT NOT NULL,' .
        'updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP' .
        ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $initialized = true;
}

function castaneas_db_read_raw($key) {
    $pdo = castaneas_db();
    if (!$pdo) {
        return null;
    }

    castaneas_db_init_schema($pdo);
    $stmt = $pdo->prepare('SELECT payload_json FROM content_store WHERE store_key = :store_key LIMIT 1');
    $stmt->execute(['store_key' => $key]);
    $row = $stmt->fetch();

    return $row ? $row['payload_json'] : null;
}

function castaneas_db_write_raw($key, $rawJson) {
    $pdo = castaneas_db();
    if (!$pdo) {
        return false;
    }

    castaneas_db_init_schema($pdo);
    $stmt = $pdo->prepare(
        'INSERT INTO content_store (store_key, payload_json) VALUES (:store_key, :payload_json) ' .
        'ON DUPLICATE KEY UPDATE payload_json = VALUES(payload_json), updated_at = CURRENT_TIMESTAMP'
    );

    return $stmt->execute([
        'store_key' => $key,
        'payload_json' => $rawJson,
    ]);
}

function castaneas_db_backup_raw($key, $rawJson) {
    $pdo = castaneas_db();
    if (!$pdo) {
        return false;
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS content_store_backups (' .
        'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,' .
        'store_key VARCHAR(50) NOT NULL,' .
        'payload_json LONGTEXT NOT NULL,' .
        'archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,' .
        'KEY idx_content_store_backups_key_date (store_key, archived_at)' .
        ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $stmt = $pdo->prepare('INSERT INTO content_store_backups (store_key, payload_json) VALUES (:store_key, :payload_json)');

    return $stmt->execute([
        'store_key' => $key,
        'payload_json' => $rawJson,
    ]);
}

function castaneas_json_directories() {
    $configDir = getenv('CASTANEAS_DATA_DIR');
    $dirs = [
        $configDir ? rtrim($configDir, '/\\') : null,
        dirname(__DIR__) . DIRECTORY_SEPARATOR . 'castaneas-data',
        __DIR__ . '/data',
        __DIR__ . '/uploads/data',
    ];

    return array_values(array_unique(array_filter($dirs)));
}

function castaneas_json_read_raw($key) {
    foreach (castaneas_json_directories() as $dir) {
        $file = $dir . '/' . $key . '.json';
        if (!is_file($file)) {
            continue;
        }

        $raw = file_get_contents($file);
        if ($raw !== false) {
            return $raw;
        }
    }

    return null;
}

function castaneas_json_write_raw($key, $rawJson) {
    foreach (castaneas_json_directories() as $dir) {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            continue;
        }
        if (!is_writable($dir)) {
            continue;
        }

        $file = $dir . '/' . $key . '.json';
        return file_put_contents($file, $rawJson, LOCK_EX) !== false;
    }

    return false;
}

function castaneas_storage_backend() {
    if (castaneas_db()) {
        return 'mysql';
    }

    if (castaneas_storage_json_fallback_allowed()) {
        return 'json';
    }

    return 'unavailable';
}

function castaneas_storage_read_raw($key) {
    $status = castaneas_storage_key_status($key);
    if ($status['error'] !== null) {
        return null;
    }

    $raw = castaneas_db_read_raw($key);
    if ($raw !== null) {
        return $raw;
    }

    if ($status['requires_mysql']) {
        return null;
    }

    $raw = castaneas_json_read_raw($key);
    if ($raw !== null && castaneas_db()) {
        castaneas_db_write_raw($key, $raw);
    }

    return $raw;
}

function castaneas_storage_write_raw($key, $rawJson) {
    $status = castaneas_storage_key_status($key);
    if ($status['error'] !== null) {
        return false;
    }

    if ($key === 'admin_accounts') {
        $previousRaw = castaneas_storage_read_raw($key);
        if ($previousRaw !== null && $previousRaw !== $rawJson) {
            if (!castaneas_db_backup_raw($key, $previousRaw)) {
                castaneas_admin_accounts_backup($previousRaw);
            }
        }
    }

    if ($key === 'promo_codes') {
        $previousRaw = castaneas_storage_read_raw($key);
        if ($previousRaw !== null && $previousRaw !== $rawJson) {
            castaneas_db_backup_raw($key, $previousRaw);
        }
    }

    if (castaneas_db()) {
        return castaneas_db_write_raw($key, $rawJson);
    }

    if ($status['requires_mysql']) {
        return false;
    }

    return castaneas_json_write_raw($key, $rawJson);
}

function castaneas_admin_accounts_backup($rawJson) {
    foreach (castaneas_json_directories() as $dir) {
        $backupDir = $dir . '/admin_accounts_backups';
        if (!is_dir($backupDir) && !@mkdir($backupDir, 0755, true) && !is_dir($backupDir)) {
            continue;
        }
        if (!is_writable($backupDir)) {
            continue;
        }

        try {
            $suffix = bin2hex(random_bytes(4));
        } catch (Throwable $e) {
            $suffix = uniqid('', true);
        }
        $filename = 'admin_accounts_' . gmdate('Ymd_His') . '_' . $suffix . '.json';
        file_put_contents($backupDir . '/' . $filename, $rawJson, LOCK_EX);
        return;
    }
}

function castaneas_storage_status() {
    $config = castaneas_db_config();
    $pdo = castaneas_db();
    $tableExists = false;
    $keys = [];

    if ($pdo) {
        castaneas_db_init_schema($pdo);
        $tableExists = true;

        try {
            $stmt = $pdo->query('SELECT store_key, updated_at FROM content_store ORDER BY store_key ASC');
            $keys = $stmt->fetchAll();
        } catch (Throwable $e) {
            $tableExists = false;
        }
    }

    return [
        'backend' => castaneas_storage_backend(),
        'json_fallback_allowed' => castaneas_storage_json_fallback_allowed(),
        'db_config_file_found' => castaneas_db_config_file_found(),
        'db_env_configured' => ($config['host'] !== '' && $config['name'] !== '' && $config['user'] !== ''),
        'pdo_mysql_loaded' => extension_loaded('pdo_mysql'),
        'db_connected' => $pdo !== null,
        'content_store_ready' => $tableExists,
        'stored_keys' => $keys,
        'key_statuses' => array_map('castaneas_storage_key_status', castaneas_allowed_keys()),
        'json_dirs' => castaneas_json_directories(),
    ];
}