<?php
// Configuration de la base de données - SGDI MVP
// Support des variables d'environnement pour Railway.app

// Charger le .env local avant de lire la configuration BD
// (config/app.php est chargé après ce fichier, trop tard pour DB_*)
$envFile = __DIR__ . '/../.env';
if (file_exists($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (strpos(trim($line), '#') === 0 || strpos($line, '=') === false) continue;
        list($key, $value) = array_map('trim', explode('=', $line, 2));
        if ($key !== '' && !isset($_ENV[$key]) && getenv($key) === false) {
            $_ENV[$key] = $value;
            putenv("$key=$value");
        }
    }
}

// Helper pour récupérer les variables d'environnement (compatible Railway)
function getEnvVar($key, $default = '') {
    return $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key) ?: $default;
}

define('DB_HOST', getEnvVar('MYSQL_HOST', getEnvVar('DB_HOST', 'localhost')));
define('DB_NAME', getEnvVar('MYSQL_DATABASE', getEnvVar('DB_NAME', 'sgdi_mvp')));
define('DB_USER', getEnvVar('MYSQL_USER', getEnvVar('DB_USER', 'root')));
define('DB_PASS', getEnvVar('MYSQL_PASSWORD', getEnvVar('DB_PASS', '')));
define('DB_PORT', getEnvVar('MYSQL_PORT', getEnvVar('DB_PORT', '3306')));
define('DB_CHARSET', 'utf8mb4');

try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET,
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            // Une seule commande : client, connexion et résultats en utf8mb4
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4"
        ]
    );
} catch (PDOException $e) {
    // Ne pas exposer les détails de connexion (hôte, utilisateur) à l'écran
    error_log("Erreur de connexion à la base de données: " . $e->getMessage());
    http_response_code(503);
    die("Erreur de connexion à la base de données. Veuillez réessayer plus tard.");
}
?>