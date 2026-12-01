<?php
// Ancienne page « validation du rapport / décision » du Directeur, d'un circuit antérieur
// (statuts « valide » et « décidé », qui ne sont plus utilisés). Conservée pour les liens existants :
// elle oriente vers l'étape actuelle du dossier.
require_once '../../includes/auth.php';
requireLogin();
$id = (int) ($_GET['id'] ?? 0);
$statut = null;
if ($id) {
    $stmt = $pdo->prepare('SELECT statut FROM dossiers WHERE id = ?');
    $stmt->execute([$id]);
    $statut = $stmt->fetchColumn();
}
$cibles = [
    'visa_sous_directeur' => 'modules/directeur/viser.php?id=',
    'visa_directeur' => 'modules/ministre/decider.php?id=',
    'inspecte' => 'modules/chef_commission/valider_inspection.php?id=',
];
redirect(url($statut && isset($cibles[$statut]) ? $cibles[$statut] . $id : ($id ? 'modules/dossiers/view.php?id=' . $id : 'dashboard.php')));
