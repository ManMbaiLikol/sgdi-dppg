<?php
// Dossiers en retard : ceux qui dépassent le délai indicatif de leur étape (voir includes/relances.php)
require_once '../../includes/auth.php';
require_once 'functions.php';
require_once '../../includes/relances.php';

requireLogin();
if (!in_array($_SESSION['user_role'], ['chef_service', 'sous_directeur', 'directeur', 'admin'], true)) {
    redirect(url('dashboard.php'), 'Page réservée au Chef de Service, au Sous-Directeur, au Directeur et à l\'administrateur.', 'error');
}

$dossiers = relancesDossiersEnRetard();

// Retards par étape, pour le résumé
$par_etape = [];
foreach ($dossiers as $d) {
    $par_etape[$d['statut']] = ($par_etape[$d['statut']] ?? 0) + 1;
}

$page_title = 'Dossiers en retard';
require_once '../../includes/ui.php';
require_once '../../includes/header.php';
?>
<div class="container-fluid">
    <?php echo uiPageHeader('Dossiers en retard', 'Dossiers qui dépassent le délai indicatif de leur étape'); ?>

    <div class="card mb-3">
        <div class="card-body small">
            <strong>Délais indicatifs par étape :</strong>
            <?php
            $morceaux = [];
            foreach (WF_DELAIS as $statut => $jours) {
                $morceaux[] = sanitize(getStatutLabel($statut)) . ' : ' . $jours . ' j'
                            . (!empty($par_etape[$statut]) ? ' <span class="badge bg-danger">' . (int) $par_etape[$statut] . '</span>' : '');
            }
            echo implode(' · ', $morceaux);
            ?>
            <div class="text-muted mt-1">
                Au-delà du délai, la personne qui doit agir est relancée, puis rappelée chaque semaine ;
                à deux fois le délai, son supérieur direct est informé.
            </div>
        </div>
    </div>

    <?php if (!$dossiers): ?>
        <?php echo uiEmptyState('Aucun dossier en retard', 'Tous les dossiers en instruction sont dans les délais.', 'fa-circle-check'); ?>
    <?php else: ?>
    <div class="card">
        <div class="table-responsive">
            <table class="table table-sgdi table-hover table-stack mb-0">
                <thead>
                    <tr>
                        <th>N° dossier</th>
                        <th>Demandeur</th>
                        <th>Étape</th>
                        <th class="text-end">Depuis</th>
                        <th class="text-end">Retard</th>
                        <th>En attente de</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($dossiers as $d): $r = $d['retard']; ?>
                    <tr>
                        <td data-label="N° dossier">
                            <a class="cell-main mono" href="<?php echo url('modules/dossiers/view.php?id=' . (int) $d['id'] . '#etape'); ?>"><?php echo sanitize($d['numero']); ?></a>
                        </td>
                        <td data-label="Demandeur">
                            <?php echo sanitize($d['nom_demandeur']); ?>
                            <div class="small text-muted"><?php echo sanitize(getTypeLabel($d['type_infrastructure'], $d['sous_type'])); ?><?php echo $d['ville'] ? ' · ' . sanitize($d['ville']) : ''; ?></div>
                        </td>
                        <td data-label="Étape"><?php echo uiStatutBadge($d['statut']); ?></td>
                        <td data-label="Depuis" class="text-end text-nowrap">
                            <?php echo date('d/m/Y', strtotime($r['depuis'])); ?>
                            <div class="small text-muted"><?php echo (int) $r['jours']; ?> j (délai <?php echo (int) $r['delai']; ?> j)</div>
                        </td>
                        <td data-label="Retard" class="text-end">
                            <span class="badge <?php echo $r['jours'] >= 2 * $r['delai'] ? 'bg-danger' : 'bg-warning text-dark'; ?>">+<?php echo (int) $r['retard']; ?> j</span>
                        </td>
                        <td data-label="En attente de" class="small">
                            <?php foreach ($d['attentes'] as $a): ?>
                                <div><?php echo sanitize(wfMajuscule($a['qui'])); ?> : <?php echo sanitize($a['quoi']); ?></div>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php require_once '../../includes/footer.php'; ?>
