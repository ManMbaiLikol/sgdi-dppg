<?php
// Avis sur les dossiers : envoi et réponse (POST), boîte « Mes avis » (GET)
require_once '../../includes/auth.php';
require_once 'functions.php';
require_once '../../includes/avis.php';

requireLogin();
$user_id = (int) $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $dossier_id = (int) ($_POST['dossier_id'] ?? 0);
    $parent_id = (int) ($_POST['parent_id'] ?? 0) ?: null;

    // Retour uniquement vers une page de l'application (pas de redirection externe)
    $retour = (string) ($_POST['retour'] ?? '');
    $retour_url = (preg_match('#^/[^/\\\\]#', $retour) && strpos($retour, '//') === false)
        ? $retour : url('modules/dossiers/view.php?id=' . $dossier_id);
    $retour_url = preg_replace('/#.*$/', '', $retour_url) . '#avis';

    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        redirect($retour_url, 'Jeton de sécurité invalide, veuillez réessayer.', 'error');
    }

    // « Répondre à tous » : ajoute les autres destinataires de l'avis d'origine
    $destinataires = (array) ($_POST['destinataires'] ?? []);
    if (!empty($_POST['destinataires_tous'])) {
        $destinataires = array_merge($destinataires, explode(',', (string) $_POST['destinataires_tous']));
    }

    $r = avisEnvoyer($dossier_id, $user_id, $_SESSION['user_role'], $_POST['message'] ?? '', $destinataires, $parent_id);
    redirect($retour_url, $r['message'], $r['ok'] ? 'success' : 'error');
}

// ---- Boîte « Mes avis » : reçus et envoyés, tous dossiers ----
avisInstallerTables();
$filtre = ($_GET['vue'] ?? 'recus') === 'envoyes' ? 'envoyes' : 'recus';

// Colonnes communes : l'avis, son dossier, son auteur, ses destinataires et l'avis auquel il répond
$colonnes = "a.id, a.parent_id, a.dossier_id, a.message, a.date_creation, a.auteur_id,
             d.numero, d.nom_demandeur,
             ua.prenom AS auteur_prenom, ua.nom AS auteur_nom,
             (SELECT GROUP_CONCAT(CONCAT(u2.prenom, ' ', u2.nom) ORDER BY u2.nom SEPARATOR ', ')
                FROM avis_destinataires ad2 JOIN users u2 ON u2.id = ad2.user_id WHERE ad2.avis_id = a.id) AS destinataires,
             (SELECT GROUP_CONCAT(ad3.user_id) FROM avis_destinataires ad3 WHERE ad3.avis_id = a.id) AS destinataires_ids,
             p.message AS parent_message, CONCAT(up.prenom, ' ', up.nom) AS parent_auteur";
$jointures = "JOIN dossiers d ON d.id = a.dossier_id
              JOIN users ua ON ua.id = a.auteur_id
              LEFT JOIN avis_dossier p ON p.id = a.parent_id
              LEFT JOIN users up ON up.id = p.auteur_id";

if ($filtre === 'recus') {
    $stmt = $pdo->prepare("SELECT $colonnes, ad.lu_le, (ad.lu_le IS NULL) AS non_lu
                           FROM avis_destinataires ad JOIN avis_dossier a ON a.id = ad.avis_id $jointures
                           WHERE ad.user_id = ?
                           ORDER BY ad.lu_le IS NOT NULL, a.date_creation DESC
                           LIMIT 200");
} else {
    $stmt = $pdo->prepare("SELECT $colonnes, NOW() AS lu_le, 0 AS non_lu
                           FROM avis_dossier a $jointures
                           WHERE a.auteur_id = ?
                           ORDER BY a.date_creation DESC
                           LIMIT 200");
}
$stmt->execute([$user_id]);
$avis = $stmt->fetchAll(PDO::FETCH_ASSOC);
$nb_non_lus = avisNonLus($user_id);

// Droit de répondre, calculé une fois par dossier
$peut_repondre = [];
foreach ($avis as $a) {
    $did = (int) $a['dossier_id'];
    if (!isset($peut_repondre[$did])) {
        $peut_repondre[$did] = avisPeutEcrire($did, $user_id, $_SESSION['user_role']);
    }
}

$retour = $_SERVER['REQUEST_URI'] ?? url('modules/dossiers/avis.php');
$extrait = function ($texte, $max) {
    return mb_strlen($texte) > $max ? mb_substr($texte, 0, $max) . '…' : $texte;
};

$page_title = 'Mes avis';
require_once '../../includes/header.php';
?>
<div class="container-fluid">
    <?php echo uiPageHeader('Mes avis', 'Avis échangés sur les dossiers entre intervenants'); ?>

    <ul class="nav nav-tabs mb-3">
        <li class="nav-item">
            <a class="nav-link <?php echo $filtre === 'recus' ? 'active' : ''; ?>" href="?vue=recus">
                Reçus <?php if ($nb_non_lus): ?><span class="badge bg-primary"><?php echo $nb_non_lus; ?></span><?php endif; ?>
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $filtre === 'envoyes' ? 'active' : ''; ?>" href="?vue=envoyes">Envoyés</a>
        </li>
    </ul>

    <?php if (!$avis): ?>
        <?php echo uiEmptyState($filtre === 'recus' ? 'Aucun avis reçu' : 'Aucun avis envoyé',
            'Les avis se rédigent depuis la fiche d\'un dossier, rubrique « Avis sur le dossier ».', 'fa-comments'); ?>
    <?php else: ?>
    <div class="card" id="avis">
        <ul class="list-group list-group-flush">
        <?php foreach ($avis as $a): ?>
            <li class="list-group-item py-3">
                <div class="d-flex flex-wrap justify-content-between gap-2">
                    <div class="small">
                        <a href="<?php echo url('modules/dossiers/view.php?id=' . (int) $a['dossier_id'] . '#avis'); ?>" class="fw-semibold">
                            <?php echo avisH($a['numero']); ?>
                        </a>
                        <span class="text-muted">· <?php echo avisH($a['nom_demandeur']); ?></span>
                    </div>
                    <div class="small text-muted text-nowrap">
                        <?php echo date('d/m/Y H:i', strtotime($a['date_creation'])); ?>
                        <?php if ($a['non_lu']): ?><span class="badge bg-primary ms-1">Nouveau</span><?php endif; ?>
                    </div>
                </div>

                <div class="small text-muted mt-1">
                    <?php if ($filtre === 'recus'): ?>
                        De <strong><?php echo avisH($a['auteur_prenom'] . ' ' . $a['auteur_nom']); ?></strong>
                        · à <?php echo avisH($a['destinataires']); ?>
                    <?php else: ?>
                        À <?php echo avisH($a['destinataires']); ?>
                    <?php endif; ?>
                </div>

                <?php if ($a['parent_message'] !== null): ?>
                    <!-- L'avis d'origine, au-dessus de la réponse -->
                    <div class="small text-muted border-start border-2 ps-2 mt-2">
                        En réponse à <?php echo avisH($a['parent_auteur']); ?> :
                        « <?php echo avisH($extrait($a['parent_message'], 160)); ?> »
                    </div>
                <?php endif; ?>

                <div class="mt-2<?php echo $a['non_lu'] ? ' fw-semibold' : ''; ?>" style="white-space:pre-wrap"><?php echo avisH($a['message']); ?></div>

                <?php if ($filtre === 'recus' && $peut_repondre[(int) $a['dossier_id']]): ?>
                    <?php echo avisFormulaireReponse($a, $retour); ?>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>
</div>
<?php require_once '../../includes/footer.php'; ?>
