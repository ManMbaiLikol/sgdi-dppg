<?php
// Visa en lot : Chef de Service (1/3), Sous-Directeur (2/3), Directeur (3/3).
// Chaque dossier passe séparément par le moteur du circuit (contrôles, historique, notifications) :
// un dossier refusé (déjà visé entre-temps, statut changé…) n'empêche pas de viser les autres.
// Le renvoi n'est pas proposé en lot : il exige un motif propre à chaque dossier.
require_once '../../includes/auth.php';
require_once 'functions.php';
require_once '../../includes/workflow.php';

requireLogin();

$role = $_SESSION['user_role'];
$retour = (string) ($_POST['retour'] ?? '');
$retour_url = (preg_match('#^/[^/\\\\]#', $retour) && strpos($retour, '//') === false) ? $retour : url('dashboard.php');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset(WF_VISA_EN_LOT[$role])) {
    redirect(url('dashboard.php'), 'Le visa en lot est réservé au Chef de Service, au Sous-Directeur et au Directeur.', 'error');
}
if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
    redirect($retour_url, 'Le formulaire a expiré, veuillez réessayer.', 'error');
}

$ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
if (!$ids) {
    redirect($retour_url, 'Aucun dossier sélectionné.', 'warning');
}
if (count($ids) > 100) {
    redirect($retour_url, 'Sélectionnez au plus 100 dossiers à la fois.', 'error');
}

$code = WF_VISA_EN_LOT[$role];
$observations = trim((string) ($_POST['observations'] ?? ''));
$motif = 'Visa en lot' . ($observations !== '' ? ' — ' . $observations : '');

$vises = 0;
$refus = [];
$stmt = $pdo->prepare('SELECT numero FROM dossiers WHERE id = ?');
foreach ($ids as $id) {
    $r = executerTransition($code, $id, $_SESSION['user_id'], $role, $motif);
    if ($r['ok']) {
        $vises++;
    } else {
        $stmt->execute([$id]);
        $refus[] = ($stmt->fetchColumn() ?: '#' . $id) . ' (' . $r['message'] . ')';
    }
}

$message = $vises . ' dossier(s) visé(s) et transmis à l\'étape suivante.';
if ($refus) {
    $message .= ' Non visé(s) : ' . implode(' ; ', $refus);
}
redirect($retour_url, $message, $refus ? ($vises ? 'warning' : 'error') : 'success');
