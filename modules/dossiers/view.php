<?php
// Page de détail d'un dossier - SGDI MVP
require_once '../../includes/auth.php';
require_once 'functions.php';
require_once '../daj/functions.php';
require_once '../../includes/huitaine_functions.php';
require_once '../fiche_inspection/functions.php';
require_once '../../includes/reprise_functions.php';
require_once '../../includes/avis.php';
require_once '../../includes/workflow.php';
require_once '../../includes/relances.php';

requireLogin();

$dossier_id = $_GET['id'] ?? null;

if (!$dossier_id || !is_numeric($dossier_id)) {
    redirect(url('modules/dossiers/list.php'), 'Dossier non spécifié', 'error');
}

// Récupérer tous les détails du dossier
$dossier = getDossierDetails($dossier_id);

if (!$dossier) {
    redirect(url('modules/dossiers/list.php'), 'Dossier non trouvé', 'error');
}

// Vérification stricte des permissions d'accès
if (!canAccessDossier($dossier_id, $_SESSION['user_id'], $_SESSION['user_role'])) {
    redirect(url('modules/dossiers/list.php'), 'Vous n\'avez pas l\'autorisation d\'accéder à ce dossier', 'error');
}

// Récupérer les informations complémentaires avec vérification des permissions
$documents_info = getDocumentsDossierWithPermissions($dossier_id, $_SESSION['user_id'], $_SESSION['user_role']);
$documents = array_merge($documents_info['documents_dossier'], $documents_info['documents_inspection']);
$historique = getHistoriqueDossier($dossier_id);
$paiement = getPaiementDossier($dossier_id);
$inspections = getInspectionsDossier($dossier_id);
$analyse_daj = getAnalyseDAJ($dossier_id);

// Récupérer la fiche d'inspection si elle existe
$fiche_inspection = getFicheInspectionByDossier($dossier_id);

// Vérifier s'il y a une huitaine active
$huitaine_active = null;
if ($dossier['statut'] === 'en_huitaine' && $dossier['huitaine_active_id']) {
    $sql = "SELECT h.*,
            DATEDIFF(h.date_limite, NOW()) as jours_restants,
            TIMESTAMPDIFF(HOUR, NOW(), h.date_limite) as heures_restantes
            FROM huitaine h
            WHERE h.id = ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$dossier['huitaine_active_id']]);
    $huitaine_active = $stmt->fetch();

    if ($huitaine_active && $huitaine_active['jours_restants'] < 0) {
        $huitaine_active['jours_restants'] = -$huitaine_active['jours_restants'];
        $huitaine_active['expire'] = true;
    }
}

// Reprise : station reprise par ce dossier, ou dossiers de reprise visant cette station
$reprise = repriseLiens($dossier);
$reprise_modifiable = repriseDisponible() && $dossier['sous_type'] === 'reprise'
    && hasAnyRole(['chef_service', 'admin']) && !in_array($dossier['statut'], ['autorise', 'rejete', 'repris'], true);

$page_title = 'Détail du dossier ' . $dossier['numero'];
require_once '../../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-12">
            <?php
            require_once '../../includes/ui.php';
            $actions_possibles = getActionsPossibles($dossier, $_SESSION['user_role']);
            // Liens des actions proposées par getActionsPossibles()
            $liens_actions = [
                'upload_documents' => ['modules/dossiers/upload_documents.php?id=', 'fa-upload'],
                'constituer_commission' => ['modules/dossiers/commission.php?id=', 'fa-users'],
                'creer_note_frais' => ['modules/notes_frais/create.php?dossier_id=', 'fa-file-invoice-dollar'],
                'marquer_autorise' => ['modules/dossiers/marquer_autorise.php?id=', 'fa-circle-check'],
                'gestion_operationnelle' => ['modules/dossiers/gestion_operationnelle.php?id=', 'fa-gears'],
                'analyser_dossier' => ['modules/daj/analyse.php?id=', 'fa-magnifying-glass'],
            ];
            $actions_liens = array_values(array_filter($actions_possibles, function ($a) use ($liens_actions) { return isset($liens_actions[$a['action']]); }));
            // Action du circuit de décision attendue de l'utilisateur à ce stade (mêmes conditions que les pages cibles)
            // Ce que le moteur du circuit permet à cet utilisateur sur ce dossier (droits liés au dossier :
            // président, inspecteur, DAJ de SA commission). Le bouton principal est la première action
            // d'avancement possible ; les renvois se choisissent sur la même page.
            $dossier_wf = ['id' => (int) $dossier_id, 'statut' => $dossier['statut'], 'date_modification' => $dossier['date_modification'] ?? null];
            $wf_actions = transitionsDisponibles($dossier_wf, $_SESSION['user_id'], $_SESSION['user_role']);
            $action_circuit = null;
            foreach ($wf_actions as $code => $a) {
                if (!$a['bloque'] && in_array($a['transition']['type'], ['avance', 'decision'], true) && ($page = wfPageAction($code))) {
                    $action_circuit = [$page[0], $page[1], $a['transition']['libelle']];
                    break;
                }
            }
            // Pas de doublon entre le bouton du circuit et les actions du menu qui mènent à la même page
            if ($action_circuit) {
                $actions_liens = array_values(array_filter($actions_liens, function ($a) use ($liens_actions, $action_circuit) {
                    return $liens_actions[$a['action']][0] !== $action_circuit[0];
                }));
            }
            // Le bouton principal est l'action du circuit si elle existe, sinon la première action du dossier
            $action_principale = $action_circuit ? null : ($actions_liens[0] ?? null);
            $actions_menu = $action_circuit ? $actions_liens : array_slice($actions_liens, 1);
            $statuts_modification_commission_bloques = ['decide', 'autorise', 'rejete', 'classe'];
            $peut_modifier_commission = $dossier['commission_date'] && !in_array($dossier['statut'], $statuts_modification_commission_bloques) && $_SESSION['user_role'] === 'chef_service';
            $peut_huitaine = hasAnyRole(['chef_service', 'admin', 'cadre_dppg', 'cadre_daj', 'chef_commission']) && $dossier['statut'] !== 'en_huitaine';
            $a_menu = hasAnyRole(['chef_service', 'admin']) || $peut_huitaine || $actions_menu || $peut_modifier_commission || $dossier['coordonnees_gps'];
            ?>

            <!-- En-tête du dossier -->
            <div class="page-header">
                <div>
                    <nav aria-label="Fil d'Ariane"><ol class="breadcrumb">
                        <li class="breadcrumb-item"><a href="<?php echo url('dashboard.php'); ?>">Tableau de bord</a></li>
                        <li class="breadcrumb-item"><a href="<?php echo url('modules/dossiers/list.php'); ?>">Dossiers</a></li>
                        <li class="breadcrumb-item active" aria-current="page"><?php echo sanitize($dossier['numero']); ?></li>
                    </ol></nav>
                    <h1 class="page-title"><?php echo sanitize($dossier['nom_demandeur'] ?: 'Dossier ' . $dossier['numero']); ?></h1>
                    <p class="page-subtitle d-flex flex-wrap align-items-center gap-2">
                        <span class="mono"><?php echo sanitize($dossier['numero']); ?></span> ·
                        <span><?php echo sanitize(getTypeLabel($dossier['type_infrastructure'], $dossier['sous_type'])); ?></span> ·
                        <?php echo uiStatutBadge($dossier['statut']); ?>
                        <?php if (in_array($dossier['statut'], ['autorise', 'historique_autorise'], true)):
                            $statut_op = $dossier['statut_operationnel'] ?: 'operationnel';
                            $phase_op = ['operationnel' => 'succes', 'ferme_temporaire' => 'attention', 'ferme_definitif' => 'danger', 'demantele' => 'preparation'][$statut_op] ?? 'preparation'; ?>
                        <span class="status-badge phase-<?php echo $phase_op; ?>"><?php echo sanitize(getStatutOperationnelLabel($statut_op)); ?></span>
                        <?php endif; ?>
                        <span class="small">Déposé le <?php echo date('d/m/Y à H:i', strtotime($dossier['date_creation'])); ?></span>
                    </p>
                </div>
                <div class="page-actions">
                    <a href="<?php echo url('modules/dossiers/list.php'); ?>" class="btn btn-ghost"><i class="fas fa-arrow-left"></i> Liste</a>
                    <?php if ($action_circuit): ?>
                    <a class="btn btn-primary" href="<?php echo url($action_circuit[0] . (int) $dossier_id); ?>"><i class="fas <?php echo $action_circuit[1]; ?>"></i> <?php echo sanitize($action_circuit[2]); ?></a>
                    <?php endif; ?>
                    <?php if ($action_principale): list($chemin, $icone) = $liens_actions[$action_principale['action']]; ?>
                    <a class="btn btn-primary" href="<?php echo url($chemin . (int) $dossier_id); ?>"><i class="fas <?php echo $icone; ?>"></i> <?php echo sanitize($action_principale['label']); ?></a>
                    <?php endif; ?>

                    <?php if ($a_menu): ?>
                    <div class="dropdown">
                        <button type="button" class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="fas fa-ellipsis"></i> Actions</button>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <?php if (hasAnyRole(['chef_service', 'admin'])): ?>
                            <li><a class="dropdown-item" href="<?php echo url('modules/dossiers/edit.php?id=' . (int) $dossier_id); ?>"><i class="fas fa-pen-to-square me-2"></i>Modifier les informations</a></li>
                            <li><a class="dropdown-item" href="<?php echo url('modules/dossiers/localisation.php?id=' . (int) $dossier_id); ?>"><i class="fas fa-location-dot me-2"></i>Localisation GPS</a></li>
                            <?php if ($dossier['coordonnees_gps'] && in_array($dossier['type_infrastructure'], ['station_service', 'reprise_station_service'])): ?>
                            <li><a class="dropdown-item" href="<?php echo url('modules/dossiers/validation_geospatiale.php?id=' . (int) $dossier_id); ?>"><i class="fas fa-ruler-combined me-2"></i>Validation géospatiale
                                <?php if ($dossier['conformite_geospatiale'] === 'non_conforme'): ?><span class="badge text-bg-danger ms-1">Non conforme</span>
                                <?php elseif ($dossier['conformite_geospatiale'] === 'conforme'): ?><span class="badge text-bg-success ms-1">Conforme</span><?php endif; ?></a></li>
                            <?php endif; ?>
                            <?php endif; ?>
                            <?php if ($dossier['coordonnees_gps']): ?>
                            <li><a class="dropdown-item" href="<?php echo url('modules/carte/index.php?dossier=' . (int) $dossier_id); ?>"><i class="fas fa-map-location-dot me-2"></i>Voir sur la carte</a></li>
                            <?php endif; ?>

                            <?php foreach ($actions_menu as $action): list($chemin, $icone) = $liens_actions[$action['action']]; ?>
                            <li><a class="dropdown-item" href="<?php echo url($chemin . (int) $dossier_id); ?>"><i class="fas <?php echo $icone; ?> me-2"></i><?php echo sanitize($action['label']); ?></a></li>
                            <?php endforeach; ?>

                            <?php if ($peut_modifier_commission): ?>
                            <li><a class="dropdown-item" href="<?php echo url('modules/dossiers/edit_commission.php?id=' . (int) $dossier_id); ?>"><i class="fas fa-user-pen me-2"></i>Modifier la commission</a></li>
                            <?php endif; ?>

                            <?php if ($peut_huitaine): ?>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="<?php echo url('modules/huitaine/creer.php?id=' . (int) $dossier_id); ?>"><i class="fas fa-hourglass-half me-2"></i>Créer une huitaine</a></li>
                            <?php endif; ?>

                            <?php if ($_SESSION['user_role'] === 'admin'): ?>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item text-danger" href="<?php echo url('modules/dossiers/delete.php?id=' . (int) $dossier_id); ?>"
                                   onclick="return confirm('ATTENTION : êtes-vous sûr de vouloir supprimer définitivement ce dossier ? Cette action est irréversible et supprimera aussi tous les documents, paiements et historiques associés.')">
                                <i class="fas fa-trash me-2"></i>Supprimer le dossier</a></li>
                            <?php endif; ?>
                        </ul>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Circuit en 11 étapes -->
            <div class="card mb-4"><div class="card-body">
                <?php echo uiWorkflowStepper($dossier['statut']); ?>
            </div></div>

            <!-- Huitaine active -->
            <?php if ($huitaine_active): $expiree = isset($huitaine_active['expire']); ?>
            <div class="alert-banner phase-<?php echo $expiree || $huitaine_active['jours_restants'] <= 2 ? 'danger' : 'attention'; ?>" role="alert">
                <i class="fas fa-hourglass-half alert-banner-icon" aria-hidden="true"></i>
                <div class="alert-banner-body">
                    <strong>Huitaine de régularisation <?php echo $expiree ? 'expirée' : 'en cours'; ?> : <?php echo sanitize(formatCompteARebours($huitaine_active['jours_restants'], $huitaine_active['heures_restantes'])); ?></strong>
                    (date limite : <?php echo formatDateTime($huitaine_active['date_limite']); ?>)<br>
                    <?php echo sanitize(ucfirst(str_replace('_', ' ', $huitaine_active['type_irregularite']))); ?> · <?php echo sanitize($huitaine_active['description']); ?>
                </div>
                <?php if (hasAnyRole(['chef_service', 'admin', 'cadre_dppg', 'cadre_daj', 'chef_commission'])): ?>
                <a href="<?php echo url('modules/huitaine/regulariser.php?id=' . (int) $huitaine_active['id']); ?>" class="btn btn-sm btn-success"><i class="fas fa-check"></i> Régulariser</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <div class="row">
                <!-- Informations principales -->
                <div class="col-lg-8">
                    <!-- Informations générales -->
                    <div class="card mb-4">
                        <div class="card-header">
                            <h5 class="card-title mb-0">
                                <i class="fas fa-info-circle"></i>
                                Informations générales
                            </h5>
                        </div>
                        <div class="card-body">
                            <div class="row">
                                <div class="col-md-6">
                                    <table class="table table-sm table-borderless">
                                        <tr>
                                            <td><strong>Numéro :</strong></td>
                                            <td><?php echo htmlspecialchars($dossier['numero']); ?></td>
                                        </tr>
                                        <tr>
                                            <td><strong>Type :</strong></td>
                                            <td>
                                                <span class="badge badge-info">
                                                    <?php echo htmlspecialchars($dossier['type_infrastructure']); ?>
                                                </span>
                                                <span class="badge badge-secondary">
                                                    <?php echo htmlspecialchars($dossier['sous_type']); ?>
                                                </span>
                                            </td>
                                        </tr>
                                        <tr>
                                            <td><strong>Statut :</strong></td>
                                            <td>
                                                <span class="badge badge-<?php echo getStatutClass($dossier['statut']); ?>">
                                                    <?php echo getStatutLabel($dossier['statut']); ?>
                                                </span>
                                            </td>
                                        </tr>
                                        <tr>
                                            <td><strong>Créé par :</strong></td>
                                            <td>
                                                <?php echo htmlspecialchars($dossier['createur_prenom'] . ' ' . $dossier['createur_nom']); ?>
                                            </td>
                                        </tr>
                                        <?php if ($dossier['validation_geospatiale_faite'] && $dossier['conformite_geospatiale']): ?>
                                        <tr>
                                            <td><strong>Conformité géospatiale :</strong></td>
                                            <td>
                                                <span class="badge badge-<?php echo $dossier['conformite_geospatiale'] === 'conforme' ? 'success' : 'danger'; ?>">
                                                    <i class="fas fa-<?php echo $dossier['conformite_geospatiale'] === 'conforme' ? 'check-circle' : 'exclamation-triangle'; ?>"></i>
                                                    <?php echo strtoupper($dossier['conformite_geospatiale']); ?>
                                                </span>
                                                <br>
                                                <a href="<?php echo url('modules/dossiers/validation_geospatiale.php?id=' . $dossier_id); ?>"
                                                   class="btn btn-sm btn-outline-primary mt-2">
                                                    <i class="fas fa-eye"></i> Voir les détails
                                                </a>
                                            </td>
                                        </tr>
                                        <?php endif; ?>
                                    </table>
                                </div>
                                <div class="col-md-6">
                                    <table class="table table-sm table-borderless">
                                        <tr>
                                            <td><strong>Date création :</strong></td>
                                            <td><?php echo date('d/m/Y H:i', strtotime($dossier['date_creation'])); ?></td>
                                        </tr>
                                        <tr>
                                            <td><strong>Dernière modification :</strong></td>
                                            <td><?php echo date('d/m/Y H:i', strtotime($dossier['date_modification'])); ?></td>
                                        </tr>
                                        <?php if ($dossier['coordonnees_gps']): ?>
                                        <?php
                                        require_once '../../includes/map_functions.php';
                                        $coords = parseGPSCoordinates($dossier['coordonnees_gps']);
                                        ?>
                                        <tr>
                                            <td><strong>Coordonnées GPS :</strong></td>
                                            <td>
                                                <code><?php echo htmlspecialchars($dossier['coordonnees_gps']); ?></code>
                                                <?php if ($coords): ?>
                                                <br>
                                                <small class="text-muted">
                                                    <i class="fas fa-map-marked-alt"></i>
                                                    <?php echo formatGPSCoordinates($coords['latitude'], $coords['longitude'], 'dms'); ?>
                                                </small>
                                                <br>
                                                <div class="btn-group-modern mt-2">
                                                    <a href="<?php echo getGoogleMapsLink($coords['latitude'], $coords['longitude']); ?>"
                                                       target="_blank" class="btn btn-sm btn-outline-primary">
                                                        <i class="fas fa-map"></i> Voir sur Google Maps
                                                    </a>
                                                    <a href="<?php echo url('modules/dossiers/localisation.php?id=' . $dossier_id); ?>"
                                                       class="btn btn-sm btn-outline-secondary">
                                                        <i class="fas fa-edit"></i> Modifier
                                                    </a>
                                                </div>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php endif; ?>

                                        <?php if ($dossier['annee_mise_en_service']): ?>
                                        <tr>
                                            <td><strong>Année de mise en service :</strong></td>
                                            <td>
                                                <span class="badge bg-info">
                                                    <i class="fas fa-calendar-alt"></i> <?php echo htmlspecialchars($dossier['annee_mise_en_service']); ?>
                                                </span>
                                                <?php if ($dossier['est_historique']): ?>
                                                <br><small class="text-muted">Dossier historique</small>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php endif; ?>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Informations du demandeur -->
                    <div class="card mb-4">
                        <div class="card-header">
                            <h5 class="card-title mb-0">
                                <i class="fas fa-user"></i>
                                Informations du demandeur
                            </h5>
                        </div>
                        <div class="card-body">
                            <div class="row">
                                <div class="col-md-6">
                                    <table class="table table-sm table-borderless">
                                        <tr>
                                            <td><strong>Nom :</strong></td>
                                            <td><?php echo htmlspecialchars($dossier['nom_demandeur']); ?></td>
                                        </tr>
                                        <tr>
                                            <td><strong>Contact :</strong></td>
                                            <td><?php echo htmlspecialchars($dossier['contact_demandeur'] ?? 'Non précisé'); ?></td>
                                        </tr>
                                    </table>
                                </div>
                                <div class="col-md-6">
                                    <table class="table table-sm table-borderless">
                                        <tr>
                                            <td><strong>Téléphone :</strong></td>
                                            <td><?php echo htmlspecialchars($dossier['telephone_demandeur'] ?? 'Non précisé'); ?></td>
                                        </tr>
                                        <tr>
                                            <td><strong>Email :</strong></td>
                                            <td><?php echo htmlspecialchars($dossier['email_demandeur'] ?? 'Non précisé'); ?></td>
                                        </tr>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>

                    <?php if (repriseDisponible() && ($dossier['sous_type'] === 'reprise' || $reprise['reprises'])): ?>
                    <!-- Reprise de station -->
                    <div class="card mb-4" id="reprise">
                        <div class="card-header">
                            <h5 class="card-title mb-0"><i class="fas fa-right-left"></i> Reprise de station</h5>
                        </div>
                        <div class="card-body">
                            <?php if ($dossier['sous_type'] === 'reprise'): ?>
                                <?php if ($reprise['station']): $st = $reprise['station']; ?>
                                <p class="mb-2">Ce dossier reprend la station
                                    <a href="<?php echo url('modules/dossiers/view.php?id=' . (int) $st['id']); ?>"><strong><?php echo sanitize($st['nom_demandeur']); ?></strong> (<?php echo sanitize($st['numero']); ?>)</a>
                                    <?php echo $st['ville'] ? '· ' . sanitize($st['ville']) : ''; ?>
                                    <?php echo uiStatutBadge($st['statut']); ?>
                                </p>
                                <p class="small text-muted-sgdi mb-0">
                                    <?php echo $st['statut'] === 'repris'
                                        ? 'Reprise approuvée : la station continue au registre et sur les cartes sous la dénomination de ce dossier.'
                                        : 'À l\'approbation ministérielle, la station continuera au registre et sur les cartes sous la dénomination de ce dossier, au même emplacement.'; ?>
                                </p>
                                <?php if ($reprise_modifiable): ?>
                                <form method="post" action="<?php echo url('modules/dossiers/lier_reprise.php'); ?>" class="mt-2" onsubmit="return confirm('Retirer le lien avec cette station ?');">
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="dossier_id" value="<?php echo (int) $dossier_id; ?>">
                                    <button type="submit" name="action" value="delier" class="btn btn-sm btn-outline-secondary"><i class="fas fa-link-slash"></i> Retirer le lien</button>
                                </form>
                                <?php endif; ?>
                                <?php else: ?>
                                <div class="alert-banner phase-attention mb-2">
                                    <i class="fas fa-triangle-exclamation alert-banner-icon" aria-hidden="true"></i>
                                    <div class="alert-banner-body">La station reprise n'est pas renseignée : à l'approbation, l'ancienne station resterait affichée à côté de la nouvelle.</div>
                                </div>
                                <?php if ($reprise_modifiable): ?>
                                <form method="post" action="<?php echo url('modules/dossiers/lier_reprise.php'); ?>" id="form-lier-reprise">
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="dossier_id" value="<?php echo (int) $dossier_id; ?>">
                                    <input type="hidden" name="action" value="lier">
                                    <input type="hidden" name="station_id" id="station_id">
                                    <label for="recherche_station" class="form-label">Rechercher la station reprise</label>
                                    <input type="search" class="form-control" id="recherche_station" placeholder="Nom, numéro, opérateur, ville ou quartier" autocomplete="off">
                                    <div class="list-group mt-1" id="resultats-station"></div>
                                </form>
                                <script>
                                (function () {
                                    var champ = document.getElementById('recherche_station'), res = document.getElementById('resultats-station'), minuterie, liste = [];
                                    var esc = function (s) { var d = document.createElement('div'); d.textContent = s == null ? '' : s; return d.innerHTML; };
                                    champ.addEventListener('input', function () {
                                        clearTimeout(minuterie);
                                        var q = champ.value.trim();
                                        if (q.length < 2) { res.innerHTML = ''; return; }
                                        minuterie = setTimeout(function () {
                                            fetch('<?php echo url('modules/dossiers/stations_reprise.php'); ?>?type=<?php echo urlencode($dossier['type_infrastructure']); ?>&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                                                .then(function (r) { return r.json(); })
                                                .then(function (json) {
                                                    liste = (json.stations || []).filter(function (s) { return s.id !== <?php echo (int) $dossier_id; ?>; });
                                                    res.innerHTML = liste.length ? liste.map(function (s, i) {
                                                        return '<button type="button" class="list-group-item list-group-item-action" data-i="' + i + '"><strong>' + esc(s.nom) + '</strong> <span class="small text-muted-sgdi">' + esc(s.numero) + '</span><br><span class="small">' +
                                                            esc([s.quartier, s.ville, s.region].filter(Boolean).join(', ')) + (s.operateur ? ' · ' + esc(s.operateur) : '') + '</span></button>';
                                                    }).join('') : '<div class="list-group-item small text-muted-sgdi">Aucune infrastructure en activité ne correspond.</div>';
                                                });
                                        }, 250);
                                    });
                                    res.addEventListener('click', function (e) {
                                        var b = e.target.closest('[data-i]');
                                        if (!b) return;
                                        var s = liste[+b.getAttribute('data-i')];
                                        if (confirm('Lier ce dossier à la station « ' + s.nom + ' » (' + s.numero + ') ?')) {
                                            document.getElementById('station_id').value = s.id;
                                            document.getElementById('form-lier-reprise').submit();
                                        }
                                    });
                                })();
                                </script>
                                <?php endif; ?>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php if ($reprise['reprises']): ?>
                            <p class="mb-1<?php echo $dossier['sous_type'] === 'reprise' ? ' mt-3' : ''; ?>">Dossiers de reprise de cette station :</p>
                            <ul class="mb-0">
                                <?php foreach ($reprise['reprises'] as $r): ?>
                                <li><a href="<?php echo url('modules/dossiers/view.php?id=' . (int) $r['id']); ?>"><?php echo sanitize($r['numero']); ?></a>
                                    · <?php echo sanitize($r['operateur_proprietaire'] ?: $r['nom_demandeur']); ?> <?php echo uiStatutBadge($r['statut']); ?></li>
                                <?php endforeach; ?>
                            </ul>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Localisation -->
                    <div class="card mb-4">
                        <div class="card-header">
                            <h5 class="card-title mb-0">
                                <i class="fas fa-map-marker-alt"></i>
                                Localisation
                            </h5>
                        </div>
                        <div class="card-body">
                            <div class="row">
                                <div class="col-md-6">
                                    <table class="table table-sm table-borderless">
                                        <tr>
                                            <td><strong>Région :</strong></td>
                                            <td><?php echo htmlspecialchars($dossier['region'] ?? 'Non précisé'); ?></td>
                                        </tr>
                                        <tr>
                                            <td><strong>Département :</strong></td>
                                            <td><?php echo htmlspecialchars($dossier['departement'] ?? 'Non précisé'); ?></td>
                                        </tr>
                                        <tr>
                                            <td><strong>Arrondissement :</strong></td>
                                            <td><?php echo htmlspecialchars($dossier['arrondissement'] ?? 'Non précisé'); ?></td>
                                        </tr>
                                        <tr>
                                            <td><strong>Ville :</strong></td>
                                            <td><?php echo htmlspecialchars($dossier['ville'] ?? 'Non précisé'); ?></td>
                                        </tr>
                                    </table>
                                </div>
                                <div class="col-md-6">
                                    <table class="table table-sm table-borderless">
                                        <tr>
                                            <td><strong>Quartier :</strong></td>
                                            <td><?php echo htmlspecialchars($dossier['quartier'] ?? 'Non précisé'); ?></td>
                                        </tr>
                                        <tr>
                                            <td><strong>Lieu-dit :</strong></td>
                                            <td><?php echo htmlspecialchars($dossier['lieu_dit'] ?? 'Non précisé'); ?></td>
                                        </tr>
                                        <tr>
                                            <td><strong>Type de zone :</strong></td>
                                            <td>
                                                <?php
                                                $zone_type = $dossier['zone_type'] ?? 'urbaine';
                                                if ($zone_type === 'rurale'):
                                                ?>
                                                <span class="badge bg-success">
                                                    <i class="fas fa-tree"></i> Zone rurale
                                                </span>
                                                <?php else: ?>
                                                <span class="badge bg-primary">
                                                    <i class="fas fa-city"></i> Zone urbaine
                                                </span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Informations spécifiques selon le type -->
                    <?php if ($dossier['operateur_proprietaire'] || $dossier['entreprise_beneficiaire'] || $dossier['entreprise_installatrice']): ?>
                    <div class="card mb-4">
                        <div class="card-header">
                            <h5 class="card-title mb-0">
                                <i class="fas fa-building"></i>
                                Informations spécifiques
                            </h5>
                        </div>
                        <div class="card-body">
                            <table class="table table-sm table-borderless">
                                <?php if ($dossier['operateur_proprietaire']): ?>
                                <tr>
                                    <td><strong>Opérateur propriétaire :</strong></td>
                                    <td><?php echo htmlspecialchars($dossier['operateur_proprietaire']); ?></td>
                                </tr>
                                <?php endif; ?>
                                <?php if ($dossier['entreprise_beneficiaire']): ?>
                                <tr>
                                    <td><strong>Entreprise bénéficiaire :</strong></td>
                                    <td><?php echo htmlspecialchars($dossier['entreprise_beneficiaire']); ?></td>
                                </tr>
                                <?php endif; ?>
                                <?php if ($dossier['entreprise_installatrice']): ?>
                                <tr>
                                    <td><strong>Entreprise installatrice :</strong></td>
                                    <td><?php echo htmlspecialchars($dossier['entreprise_installatrice']); ?></td>
                                </tr>
                                <?php endif; ?>
                                <?php if ($dossier['contrat_livraison']): ?>
                                <tr>
                                    <td><strong>Contrat de livraison :</strong></td>
                                    <td><?php echo nl2br(htmlspecialchars($dossier['contrat_livraison'])); ?></td>
                                </tr>
                                <?php endif; ?>
                            </table>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Analyse DAJ si disponible -->
                    <?php if ($analyse_daj): ?>
                    <div class="card mb-4">
                        <div class="card-header">
                            <h5 class="card-title mb-0">
                                <i class="fas fa-gavel"></i>
                                Analyse juridique DAJ
                            </h5>
                        </div>
                        <div class="card-body">
                            <div class="row mb-3">
                                <div class="col-md-6">
                                    <strong>Statut d'analyse :</strong>
                                    <?php
                                    $badge_class = 'secondary';
                                    switch ($analyse_daj['statut_analyse']) {
                                        case 'conforme': $badge_class = 'success'; break;
                                        case 'conforme_avec_reserves': $badge_class = 'warning'; break;
                                        case 'non_conforme': $badge_class = 'danger'; break;
                                        case 'en_cours': $badge_class = 'info'; break;
                                    }
                                    ?>
                                    <span class="badge badge-<?php echo $badge_class; ?>">
                                        <?php echo ucfirst(str_replace('_', ' ', $analyse_daj['statut_analyse'])); ?>
                                    </span>
                                </div>
                                <div class="col-md-6">
                                    <strong>Date d'analyse :</strong>
                                    <?php echo date('d/m/Y H:i', strtotime($analyse_daj['date_analyse'])); ?>
                                </div>
                            </div>
                            <?php if ($analyse_daj['observations']): ?>
                            <div class="mb-3">
                                <strong>Observations :</strong>
                                <p class="mt-1"><?php echo nl2br(htmlspecialchars($analyse_daj['observations'])); ?></p>
                            </div>
                            <?php endif; ?>
                            <?php if ($analyse_daj['documents_manquants']): ?>
                            <div class="mb-3">
                                <strong>Documents manquants :</strong>
                                <p class="mt-1"><?php echo nl2br(htmlspecialchars($analyse_daj['documents_manquants'])); ?></p>
                            </div>
                            <?php endif; ?>
                            <?php if ($analyse_daj['recommandations']): ?>
                            <div class="mb-3">
                                <strong>Recommandations :</strong>
                                <p class="mt-1"><?php echo nl2br(htmlspecialchars($analyse_daj['recommandations'])); ?></p>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Sidebar avec infos complémentaires -->
                <div class="col-lg-4">
                    <!-- Où en est ce dossier : étape, ancienneté, ce que l'utilisateur peut faire ou qui doit agir -->
                    <?php
                    $statuts_clos = ['autorise', 'rejete', 'historique_autorise', 'repris', 'ferme', 'suspendu'];
                    $instruction_close = in_array($dossier['statut'], $statuts_clos, true);
                    $depuis = $instruction_close ? null : wfDepuisQuand($dossier_wf);
                    $jours = wfJoursDepuis($depuis); // calculé par MySQL (fuseau horaire de la base)
                    // Actions de l'utilisateur, regroupées par page (viser / renvoyer se font au même endroit)
                    $groupes = [];
                    foreach ($wf_actions as $code => $a) {
                        if ($code === 'ouvrir_huitaine' || !($page = wfPageAction($code))) {
                            continue;
                        }
                        $groupes[$page[0]]['icone'] = $page[1];
                        if ($a['bloque']) {
                            $groupes[$page[0]]['blocages'][] = $a['bloque'];
                        } else {
                            $groupes[$page[0]]['possible'] = true;
                            $groupes[$page[0]]['libelles'][] = $a['transition']['libelle'];
                        }
                    }
                    // Ce qui est attendu : ce qui revient à l'utilisateur devient un bouton, le reste « En attente de »
                    $en_attente_de = [];
                    foreach ($instruction_close ? [] : wfQuiDoitAgir($dossier_wf) as $attente) {
                        $le_concerne = $attente['intervenant'] && wfEstIntervenant($attente['intervenant'], (int) $dossier_id, $_SESSION['user_id'], $_SESSION['user_role']);
                        if (!$le_concerne) {
                            $en_attente_de[] = $attente;
                        } elseif ($attente['page'] && empty($groupes[$attente['page']]['possible'])) {
                            $groupes[$attente['page']] = ['icone' => 'fa-arrow-right', 'possible' => true, 'libelles' => [wfMajuscule($attente['quoi'])]];
                        }
                    }
                    ?>
                    <div class="card mb-4" id="etape">
                        <div class="card-header">
                            <h6 class="card-title mb-0"><i class="fas fa-route me-1" aria-hidden="true"></i> Où en est ce dossier</h6>
                        </div>
                        <div class="card-body">
                            <p class="mb-2">
                                <?php echo uiStatutBadge($dossier['statut']); ?>
                                <?php if ($depuis): ?>
                                <span class="small text-muted d-block mt-1">
                                    Depuis le <?php echo date('d/m/Y', strtotime($depuis)); ?>
                                    (<?php echo $jours === 0 ? 'aujourd\'hui' : ($jours === 1 ? '1 jour' : $jours . ' jours'); ?>)
                                </span>
                                <?php if ($retard = wfRetard($dossier_wf)): ?>
                                <span class="badge <?php echo $retard['jours'] >= 2 * $retard['delai'] ? 'bg-danger' : 'bg-warning text-dark'; ?> mt-1">
                                    <i class="fas fa-clock me-1" aria-hidden="true"></i>En retard de <?php echo (int) $retard['retard']; ?> j
                                    (délai indicatif : <?php echo (int) $retard['delai']; ?> j)
                                </span>
                                <?php endif; ?>
                                <?php endif; ?>
                            </p>

                            <?php if ($instruction_close): ?>
                                <p class="small text-muted mb-0">L'instruction de ce dossier est close.</p>
                            <?php endif; ?>
                            <?php
                            $possibles = array_filter($groupes, function ($g) { return !empty($g['possible']); });
                            // Action bloquée : on n'en donne la raison que si « En attente de » ne l'explique pas déjà
                            $blocage = null;
                            if (!$possibles && !$en_attente_de) {
                                foreach ($groupes as $g) {
                                    if (!empty($g['blocages'])) { $blocage = $g['blocages'][0]; break; }
                                }
                            }
                            ?>
                            <?php if ($possibles): ?>
                                <div class="small fw-semibold mb-2">À vous d'agir</div>
                                <?php foreach ($possibles as $chemin => $g): ?>
                                    <a class="btn btn-primary btn-sm w-100 text-start mb-2" href="<?php echo url($chemin . (int) $dossier_id); ?>">
                                        <i class="fas <?php echo $g['icone']; ?> me-1" aria-hidden="true"></i>
                                        <?php echo sanitize(implode(' · ', $g['libelles'])); ?>
                                    </a>
                                <?php endforeach; ?>
                            <?php elseif ($blocage): ?>
                                <p class="small text-muted mb-2"><i class="fas fa-lock me-1" aria-hidden="true"></i><?php echo sanitize($blocage); ?></p>
                            <?php endif; ?>
                            <?php if ($en_attente_de): ?>
                                <div class="small fw-semibold mb-1<?php echo $possibles ? ' mt-2' : ''; ?>">En attente de</div>
                                <ul class="small mb-0 ps-3">
                                    <?php foreach ($en_attente_de as $attente): ?>
                                    <li><?php echo sanitize(wfMajuscule($attente['qui'])); ?> : <?php echo sanitize($attente['quoi']); ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Avis échangés entre intervenants -->
                    <?php echo avisBloc($dossier_id); ?>

                    <!-- Commission -->
                    <?php if ($dossier['commission_date']): ?>
                    <div class="card mb-4">
                        <div class="card-header">
                            <h6 class="card-title mb-0">
                                <i class="fas fa-users"></i>
                                Commission
                            </h6>
                        </div>
                        <div class="card-body">
                            <p><strong>Constituée le :</strong><br>
                            <?php echo date('d/m/Y', strtotime($dossier['commission_date'])); ?></p>

                            <p><strong>Statut :</strong><br>
                            <span class="badge badge-info"><?php echo htmlspecialchars($dossier['commission_statut']); ?></span></p>

                            <div class="row">
                                <div class="col-md-4">
                                    <p><strong>Chef de commission :</strong><br>
                                    <?php if ($dossier['chef_nom'] && $dossier['chef_prenom']): ?>
                                        <?php echo htmlspecialchars($dossier['chef_prenom'] . ' ' . $dossier['chef_nom']); ?>
                                        <br><small class="text-muted"><?php echo ucfirst($dossier['chef_commission_role']); ?></small>
                                    <?php else: ?>
                                        <span class="text-muted">Non défini</span>
                                    <?php endif; ?>
                                    </p>
                                </div>
                                <div class="col-md-4">
                                    <p><strong>Cadre DPPG :</strong><br>
                                    <?php if ($dossier['dppg_nom'] && $dossier['dppg_prenom']): ?>
                                        <?php echo htmlspecialchars($dossier['dppg_prenom'] . ' ' . $dossier['dppg_nom']); ?>
                                    <?php else: ?>
                                        <span class="text-muted">Non défini</span>
                                    <?php endif; ?>
                                    </p>
                                </div>
                                <div class="col-md-4">
                                    <p><strong>Cadre DAJ :</strong><br>
                                    <?php if ($dossier['daj_nom'] && $dossier['daj_prenom']): ?>
                                        <?php echo htmlspecialchars($dossier['daj_prenom'] . ' ' . $dossier['daj_nom']); ?>
                                    <?php else: ?>
                                        <span class="text-muted">Non défini</span>
                                    <?php endif; ?>
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Paiement -->
                    <?php if ($paiement): ?>
                    <div class="card mb-4">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <h6 class="card-title mb-0">
                                <i class="fas fa-money-bill"></i>
                                Paiement
                            </h6>
                            <a href="<?php echo url('modules/paiements/export_pdf.php?id=' . $paiement['id']); ?>"
                               class="btn btn-success btn-sm" target="_blank"
                               title="Télécharger le reçu de paiement">
                                <i class="fas fa-file-pdf"></i> Reçu PDF
                            </a>
                        </div>
                        <div class="card-body">
                            <p><strong>Montant :</strong><br>
                            <?php echo number_format($paiement['montant'], 0, ',', ' '); ?> FCFA</p>

                            <p><strong>Date :</strong><br>
                            <?php echo date('d/m/Y H:i', strtotime($paiement['date_paiement'])); ?></p>

                            <p><strong>Mode :</strong><br>
                            <?php echo htmlspecialchars($paiement['mode_paiement']); ?></p>

                            <?php if (!empty($paiement['reference_paiement'])): ?>
                            <p><strong>Référence :</strong><br>
                            <code><?php echo htmlspecialchars($paiement['reference_paiement']); ?></code></p>
                            <?php endif; ?>

                            <p><strong>Enregistré par :</strong><br>
                            <small><?php echo htmlspecialchars(($paiement['billeteur_prenom'] ?? '') . ' ' . ($paiement['billeteur_nom'] ?? '')); ?></small></p>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Documents -->
                    <div class="card mb-4">
                        <div class="card-header">
                            <h6 class="card-title mb-0">
                                <i class="fas fa-file-alt"></i>
                                Documents du dossier
                                <span class="badge badge-secondary"><?php echo count($documents); ?></span>
                            </h6>
                        </div>
                        <div class="card-body">
                            <?php
                            // Utiliser les documents séparés par permissions
                            $documents_dossier = $documents_info['documents_dossier'];
                            $documents_inspection = $documents_info['documents_inspection'];
                            $peut_voir_documents_dossier = $documents_info['peut_voir_documents_dossier'];
                            ?>

                            <!-- Documents du dossier initial -->
                            <?php if (!$peut_voir_documents_dossier): ?>
                            <div class="alert alert-warning">
                                <h6><i class="fas fa-exclamation-triangle"></i> Accès restreint</h6>
                                <p class="mb-0">
                                    Les documents du dossier ne sont visibles que par les membres de la commission désignée
                                    pour traiter ce dossier (chef de commission, cadre DPPG et cadre DAJ).
                                </p>
                            </div>
                            <?php elseif (!empty($documents_dossier)): ?>
                            <h6 class="text-primary mb-3">
                                <i class="fas fa-folder"></i> Documents initiaux
                                <span class="badge bg-primary"><?php echo count($documents_dossier); ?></span>
                            </h6>

                            <!-- Présentation améliorée pour DAJ et cadre DPPG -->
                            <div class="table-responsive mb-4">
                                <table class="table table-hover align-middle">
                                    <thead class="table-primary">
                                        <tr>
                                            <th width="5%" class="text-center">Type</th>
                                            <th width="30%">Document</th>
                                            <th width="15%">Catégorie</th>
                                            <th width="15%">Informations</th>
                                            <th width="20%">Métadonnées</th>
                                            <th width="10%" class="text-center">Statut</th>
                                            <th width="10%" class="text-center">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php
                                        // Labels et icônes pour les types de documents
                                        $types_config = [
                                            'lettre_motivee' => ['label' => 'Lettre motivée', 'icon' => 'fas fa-envelope', 'color' => 'primary'],
                                            'rapport_delegation_regionale' => ['label' => 'Rapport délégation', 'icon' => 'fas fa-building', 'color' => 'info'],
                                            'copie_cni' => ['label' => 'Copie CNI', 'icon' => 'fas fa-id-card', 'color' => 'secondary'],
                                            'contrat_bail_notarie' => ['label' => 'Contrat notarié', 'icon' => 'fas fa-file-contract', 'color' => 'success'],
                                            'plan_masse' => ['label' => 'Plan de masse', 'icon' => 'fas fa-drafting-compass', 'color' => 'warning'],
                                            'photos_site' => ['label' => 'Photos du site', 'icon' => 'fas fa-camera', 'color' => 'danger'],
                                            'contrat_livraison' => ['label' => 'Contrat livraison', 'icon' => 'fas fa-truck', 'color' => 'dark'],
                                            'autorisation_exploitation_miniere' => ['label' => 'Auth. exploitation', 'icon' => 'fas fa-hard-hat', 'color' => 'primary'],
                                            'autorisation_prefectorale' => ['label' => 'Auth. préfectorale', 'icon' => 'fas fa-stamp', 'color' => 'info'],
                                            'plan_installation' => ['label' => 'Plan installation', 'icon' => 'fas fa-blueprint', 'color' => 'success'],
                                            'note_calcul_structure' => ['label' => 'Note calcul', 'icon' => 'fas fa-calculator', 'color' => 'warning'],
                                            'autre' => ['label' => 'Autre document', 'icon' => 'fas fa-file', 'color' => 'secondary']
                                        ];

                                        foreach ($documents_dossier as $doc):
                                            $type_config = $types_config[$doc['type_document']] ?? $types_config['autre'];
                                            $taille_mb = round($doc['taille_fichier'] / (1024 * 1024), 2);
                                            $taille_display = $taille_mb > 0 ? $taille_mb . ' MB' : round($doc['taille_fichier'] / 1024, 0) . ' KB';
                                        ?>
                                        <tr class="table-light">
                                            <td class="text-center">
                                                <i class="<?php echo $type_config['icon']; ?> fa-lg text-<?php echo $type_config['color']; ?>"></i>
                                            </td>
                                            <td>
                                                <div class="fw-bold text-truncate" style="max-width: 250px;" title="<?php echo htmlspecialchars($doc['nom_original']); ?>">
                                                    <?php echo htmlspecialchars($doc['nom_original']); ?>
                                                </div>
                                                <small class="text-muted">
                                                    <i class="fas fa-tag"></i>
                                                    ID: <?php echo $doc['id']; ?> | Uploadé le <?php echo date('d/m/Y', strtotime($doc['date_upload'])); ?>
                                                </small>
                                            </td>
                                            <td>
                                                <span class="badge bg-<?php echo $type_config['color']; ?>">
                                                    <?php echo $type_config['label']; ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div class="small">
                                                    <i class="fas fa-weight text-muted"></i> <?php echo $taille_display; ?>
                                                </div>
                                                <div class="small text-muted">
                                                    <i class="fas fa-file-code"></i> <?php echo strtoupper(pathinfo($doc['nom_original'], PATHINFO_EXTENSION)); ?>
                                                </div>
                                            </td>
                                            <td>
                                                <div class="small">
                                                    <i class="fas fa-calendar text-muted"></i>
                                                    <?php echo date('d/m/Y H:i', strtotime($doc['date_upload'])); ?>
                                                </div>
                                                <div class="small text-muted">
                                                    <i class="fas fa-user"></i>
                                                    <?php echo htmlspecialchars(($doc['uploader_prenom'] ?? '') . ' ' . ($doc['uploader_nom'] ?? '')); ?>
                                                </div>
                                            </td>
                                            <td class="text-center">
                                                <span class="badge bg-success">
                                                    <i class="fas fa-check"></i> Disponible
                                                </span>
                                            </td>
                                            <td class="text-center">
                                                <div class="btn-group-modern">
                                                    <a href="<?php echo url('modules/documents/download.php?id=' . $doc['id']); ?>"
                                                       class="btn btn-outline-primary btn-sm"
                                                       title="Télécharger le document">
                                                        <i class="fas fa-download"></i>
                                                    </a>
                                                    <?php if (in_array($_SESSION['user_role'], ['cadre_daj', 'cadre_dppg', 'chef_commission'])): ?>
                                                    <button type="button"
                                                            class="btn btn-outline-info btn-sm"
                                                            title="Prévisualiser"
                                                            onclick="previewDocument(<?php echo $doc['id']; ?>)">
                                                        <i class="fas fa-eye"></i>
                                                    </button>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Statistiques des documents pour DAJ/DPPG/Chef Commission -->
                            <?php if (in_array($_SESSION['user_role'], ['cadre_daj', 'cadre_dppg', 'chef_commission'])): ?>
                            <div class="row g-3 mb-4">
                                <div class="col-md-3">
                                    <div class="card bg-primary text-white">
                                        <div class="card-body text-center py-2">
                                            <h6 class="card-title mb-1">
                                                <i class="fas fa-file-alt"></i>
                                                Total documents
                                            </h6>
                                            <h4 class="mb-0"><?php echo count($documents_dossier); ?></h4>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="card bg-info text-white">
                                        <div class="card-body text-center py-2">
                                            <h6 class="card-title mb-1">
                                                <i class="fas fa-weight"></i>
                                                Taille totale
                                            </h6>
                                            <h4 class="mb-0">
                                                <?php
                                                $taille_totale = array_sum(array_column($documents_dossier, 'taille_fichier'));
                                                echo round($taille_totale / (1024 * 1024), 1) . ' MB';
                                                ?>
                                            </h4>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="card bg-success text-white">
                                        <div class="card-body text-center py-2">
                                            <h6 class="card-title mb-1">
                                                <i class="fas fa-calendar"></i>
                                                Dernier upload
                                            </h6>
                                            <h6 class="mb-0">
                                                <?php
                                                if (!empty($documents_dossier)) {
                                                    $derniere_date = max(array_column($documents_dossier, 'date_upload'));
                                                    echo date('d/m/Y', strtotime($derniere_date));
                                                } else {
                                                    echo 'N/A';
                                                }
                                                ?>
                                            </h6>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="card bg-warning text-dark">
                                        <div class="card-body text-center py-2">
                                            <h6 class="card-title mb-1">
                                                <i class="fas fa-list"></i>
                                                Types uniques
                                            </h6>
                                            <h4 class="mb-0">
                                                <?php
                                                $types_uniques = array_unique(array_column($documents_dossier, 'type_document'));
                                                echo count($types_uniques);
                                                ?>
                                            </h4>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php endif; ?>
                            <?php elseif ($peut_voir_documents_dossier): ?>
                            <div class="alert alert-info">
                                <i class="fas fa-info-circle"></i>
                                <strong>Aucun document initial uploadé</strong>
                            </div>
                            <?php endif; ?>

                            <!-- Documents d'inspection -->
                            <?php if (!empty($documents_inspection)): ?>
                            <h6 class="text-warning mb-3">
                                <i class="fas fa-search"></i> Documents d'inspection
                                <span class="badge bg-warning text-dark"><?php echo count($documents_inspection); ?></span>
                            </h6>
                            <div class="table-responsive mb-4">
                                <table class="table table-hover align-middle">
                                    <thead class="table-light">
                                        <tr>
                                            <th width="60" class="text-center">Type</th>
                                            <th width="30%">Document</th>
                                            <th width="20%">Informations</th>
                                            <th width="25%">Détails</th>
                                            <th width="15%" class="text-center">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php
                                        $types_labels = [
                                            'note_inspection' => ['label' => 'Note d\'inspection', 'icon' => 'fas fa-sticky-note', 'color' => 'primary', 'desc' => 'Document préliminaire'],
                                            'lettre_inspection' => ['label' => 'Lettre d\'inspection', 'icon' => 'fas fa-envelope', 'color' => 'info', 'desc' => 'Convocation officielle'],
                                            'rapport_inspection' => ['label' => 'Rapport d\'inspection', 'icon' => 'fas fa-file-alt', 'color' => 'success', 'desc' => 'Rapport technique'],
                                            'decision_motivee' => ['label' => 'Décision motivée', 'icon' => 'fas fa-gavel', 'color' => 'warning', 'desc' => 'Décision finale']
                                        ];

                                        foreach ($types_labels as $type => $config):
                                            $doc_trouve = null;
                                            foreach ($documents_inspection as $doc) {
                                                if ($doc['type_document'] === $type) {
                                                    $doc_trouve = $doc;
                                                    break;
                                                }
                                            }
                                        ?>
                                        <tr <?php echo $doc_trouve ? 'class="table-success-subtle"' : 'class="table-light"'; ?>>
                                            <td class="text-center">
                                                <div class="d-flex flex-column align-items-center">
                                                    <i class="<?php echo $config['icon']; ?> fa-lg text-<?php echo $config['color']; ?> mb-1"></i>
                                                    <span class="badge bg-<?php echo $config['color']; ?> px-2 py-1" style="font-size: 0.7rem;">
                                                        <?php echo strtoupper(substr($config['label'], 0, 4)); ?>
                                                    </span>
                                                </div>
                                            </td>
                                            <td>
                                                <div class="fw-bold text-<?php echo $config['color']; ?> mb-1" style="font-size: 0.9rem;">
                                                    <?php echo $config['label']; ?>
                                                </div>
                                                <?php if ($doc_trouve): ?>
                                                <div class="text-dark" style="font-size: 0.85rem; line-height: 1.3;">
                                                    <?php echo htmlspecialchars($doc_trouve['nom_original']); ?>
                                                </div>
                                                <small class="text-muted"><?php echo $config['desc']; ?></small>
                                                <?php else: ?>
                                                <div class="text-muted fst-italic">Document non disponible</div>
                                                <small class="text-danger">En attente d'upload</small>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($doc_trouve): ?>
                                                <div class="small">
                                                    <div class="mb-1">
                                                        <i class="fas fa-weight text-muted me-1"></i>
                                                        <strong><?php echo number_format($doc_trouve['taille_fichier'] / 1024, 0); ?> KB</strong>
                                                    </div>
                                                    <div>
                                                        <i class="fas fa-calendar text-muted me-1"></i>
                                                        <?php echo date('d/m/Y', strtotime($doc_trouve['date_upload'])); ?>
                                                        <br><small class="text-muted"><?php echo date('H:i', strtotime($doc_trouve['date_upload'])); ?></small>
                                                    </div>
                                                </div>
                                                <?php else: ?>
                                                <span class="text-muted">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($doc_trouve): ?>
                                                <div class="small">
                                                    <div class="mb-1">
                                                        <i class="fas fa-user-shield text-muted me-1"></i>
                                                        <span class="text-success fw-bold">Équipe DPPG</span>
                                                    </div>
                                                    <div>
                                                        <i class="fas fa-check-circle text-success me-1"></i>
                                                        <span class="text-success">Disponible</span>
                                                    </div>
                                                </div>
                                                <?php else: ?>
                                                <div class="small">
                                                    <div class="mb-1">
                                                        <i class="fas fa-clock text-warning me-1"></i>
                                                        <span class="text-warning">En attente</span>
                                                    </div>
                                                    <div>
                                                        <i class="fas fa-exclamation-circle text-danger me-1"></i>
                                                        <span class="text-danger">Non uploadé</span>
                                                    </div>
                                                </div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-center">
                                                <?php if ($doc_trouve): ?>
                                                <a href="<?php echo url('modules/documents/download.php?id=' . $doc_trouve['id']); ?>"
                                                   class="btn btn-<?php echo $config['color']; ?> btn-sm"
                                                   title="Télécharger <?php echo $config['label']; ?>">
                                                    <i class="fas fa-download"></i>
                                                    <span class="d-none d-lg-inline ms-1">Télécharger</span>
                                                </a>
                                                <?php else: ?>
                                                <button class="btn btn-outline-secondary btn-sm" disabled title="Document non disponible">
                                                    <i class="fas fa-ban"></i>
                                                    <span class="d-none d-lg-inline ms-1">Indisponible</span>
                                                </button>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php elseif ($dossier['statut'] === 'inspecte' || in_array($dossier['statut'], ['valide', 'decide'])): ?>
                            <div class="alert alert-info">
                                <h6><i class="fas fa-info-circle"></i> Documents d'inspection</h6>
                                <p class="mb-0">Les documents d'inspection ne sont pas encore disponibles ou ont été supprimés.</p>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Inspections -->
                    <?php if ($inspections): ?>
                    <div class="card mb-4">
                        <div class="card-header">
                            <h6 class="card-title mb-0">
                                <i class="fas fa-search"></i>
                                Inspections
                                <span class="badge badge-secondary"><?php echo count($inspections); ?></span>
                            </h6>
                        </div>
                        <div class="card-body">
                            <?php foreach ($inspections as $inspection): ?>
                                <div class="border-bottom pb-2 mb-2">
                                    <p class="mb-1">
                                        <strong><?php echo date('d/m/Y', strtotime($inspection['date_inspection'])); ?></strong><br>
                                        <small class="text-muted">
                                            par <?php echo htmlspecialchars(($inspection['inspecteur_prenom'] ?? '') . ' ' . ($inspection['inspecteur_nom'] ?? '')); ?>
                                        </small>
                                    </p>
                                    <?php if ($inspection['observations']): ?>
                                    <p class="small mb-0"><?php echo htmlspecialchars(substr($inspection['observations'], 0, 100)) . '...'; ?></p>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Fiche d'inspection -->
                    <?php if (in_array($_SESSION['user_role'], ['cadre_dppg', 'admin', 'chef_service', 'chef_commission'])): ?>
                    <div class="card mb-4">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <h6 class="card-title mb-0">
                                <i class="fas fa-clipboard-list"></i>
                                Fiche d'inspection
                            </h6>
                            <?php if ($fiche_inspection): ?>
                                <span class="badge badge-<?php
                                    echo $fiche_inspection['statut'] === 'validee' ? 'success' :
                                        ($fiche_inspection['statut'] === 'signee' ? 'primary' : 'secondary');
                                ?>">
                                    <?php
                                        switch($fiche_inspection['statut']) {
                                            case 'brouillon': echo 'Brouillon'; break;
                                            case 'validee': echo 'Validée'; break;
                                            case 'signee': echo 'Signée'; break;
                                            default: echo ucfirst($fiche_inspection['statut']);
                                        }
                                    ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <div class="card-body">
                            <?php if ($fiche_inspection): ?>
                                <p class="mb-2">
                                    <strong>Créée le :</strong><br>
                                    <?php echo date('d/m/Y H:i', strtotime($fiche_inspection['date_creation'])); ?>
                                </p>
                                <?php if ($fiche_inspection['date_etablissement']): ?>
                                <p class="mb-2">
                                    <strong>Établie le :</strong><br>
                                    <?php echo date('d/m/Y', strtotime($fiche_inspection['date_etablissement'])); ?>
                                    <?php if ($fiche_inspection['lieu_etablissement']): ?>
                                        à <?php echo htmlspecialchars($fiche_inspection['lieu_etablissement']); ?>
                                    <?php endif; ?>
                                </p>
                                <?php endif; ?>
                                <?php if ($fiche_inspection['inspecteur_nom'] || $fiche_inspection['inspecteur_prenom']): ?>
                                <p class="mb-3">
                                    <strong>Inspecteur :</strong><br>
                                    <small class="text-muted">
                                        <?php echo htmlspecialchars($fiche_inspection['inspecteur_prenom'] . ' ' . $fiche_inspection['inspecteur_nom']); ?>
                                    </small>
                                </p>
                                <?php endif; ?>

                                <div class="btn-stack">
                                    <?php if (in_array($_SESSION['user_role'], ['cadre_dppg', 'admin']) && $fiche_inspection['statut'] === 'brouillon'): ?>
                                    <a href="<?php echo url('modules/fiche_inspection/edit.php?dossier_id=' . $dossier_id); ?>"
                                       class="btn btn-sm btn-primary">
                                        <i class="fas fa-edit"></i> Modifier la fiche
                                    </a>
                                    <?php else: ?>
                                    <a href="<?php echo url('modules/fiche_inspection/edit.php?dossier_id=' . $dossier_id); ?>"
                                       class="btn btn-sm btn-outline-primary">
                                        <i class="fas fa-eye"></i> Voir la fiche
                                    </a>
                                    <?php endif; ?>

                                    <a href="<?php echo url('modules/fiche_inspection/print_filled.php?dossier_id=' . $dossier_id); ?>"
                                       class="btn btn-sm btn-outline-success" target="_blank">
                                        <i class="fas fa-print"></i> Imprimer (remplie)
                                    </a>

                                    <a href="<?php echo url('modules/fiche_inspection/print_blank.php?type=' . $dossier['type_infrastructure']); ?>"
                                       class="btn btn-sm btn-outline-secondary" target="_blank">
                                        <i class="fas fa-file-alt"></i> Imprimer (vierge)
                                    </a>
                                </div>
                            <?php else: ?>
                                <div class="alert alert-info mb-3">
                                    <i class="fas fa-info-circle"></i>
                                    Aucune fiche d'inspection créée pour ce dossier
                                </div>
                                <?php if (in_array($_SESSION['user_role'], ['cadre_dppg', 'admin'])): ?>
                                <div class="btn-stack">
                                    <a href="<?php echo url('modules/fiche_inspection/edit.php?dossier_id=' . $dossier_id); ?>"
                                       class="btn btn-sm btn-primary">
                                        <i class="fas fa-plus"></i> Créer une fiche
                                    </a>

                                    <a href="<?php echo url('modules/fiche_inspection/print_blank.php?type=' . $dossier['type_infrastructure']); ?>"
                                       class="btn btn-sm btn-outline-secondary" target="_blank">
                                        <i class="fas fa-file-alt"></i> Imprimer formulaire vierge
                                    </a>
                                </div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Historique -->
            <div class="row">
                <div class="col-12">
                    <div class="card">
                        <div class="card-header">
                            <h2 class="card-title-sm"><i class="fas fa-clock-rotate-left me-1" aria-hidden="true"></i> Historique des actions</h2>
                            <?php if ($historique): ?><span class="text-muted-sgdi small"><?php echo count($historique); ?> action<?php echo count($historique) > 1 ? 's' : ''; ?></span><?php endif; ?>
                        </div>
                        <div class="card-body">
                            <?php if ($historique): ?>
                                <ol class="timeline-sgdi">
                                    <?php foreach ($historique as $action):
                                        $phase_action = $action['nouveau_statut'] ? uiStatut($action['nouveau_statut'])['phase'] : 'preparation'; ?>
                                    <li class="phase-<?php echo $phase_action; ?>">
                                        <span class="tl-dot" aria-hidden="true"></span>
                                        <p class="tl-title"><?php echo sanitize(ucfirst(str_replace('_', ' ', $action['action']))); ?></p>
                                        <div class="tl-meta">
                                            <?php echo date('d/m/Y à H:i', strtotime($action['date_action'])); ?>
                                            <?php if (trim(($action['prenom'] ?? '') . ($action['nom'] ?? '')) !== ''): ?>
                                            · <?php echo sanitize(trim(($action['prenom'] ?? '') . ' ' . ($action['nom'] ?? ''))); ?>
                                            <?php endif; ?>
                                        </div>
                                        <?php if ($action['description']): ?><p class="tl-text"><?php echo sanitize($action['description']); ?></p><?php endif; ?>
                                        <?php if ($action['ancien_statut'] && $action['nouveau_statut']): ?>
                                        <div class="mt-1 d-flex flex-wrap align-items-center gap-1">
                                            <?php echo uiStatutBadge($action['ancien_statut']); ?>
                                            <i class="fas fa-arrow-right small text-muted-sgdi" aria-label="devient"></i>
                                            <?php echo uiStatutBadge($action['nouveau_statut']); ?>
                                        </div>
                                        <?php endif; ?>
                                    </li>
                                    <?php endforeach; ?>
                                </ol>
                            <?php else: ?>
                                <?php echo uiEmptyState('Aucun historique disponible', '', 'fa-clock-rotate-left'); ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<style>
.timeline {
    position: relative;
    padding-left: 30px;
}

.timeline-item {
    position: relative;
    margin-bottom: 20px;
}

.timeline-marker {
    position: absolute;
    left: -34px;
    top: 0;
    width: 12px;
    height: 12px;
    border-radius: 50%;
    background-color: #007bff;
    border: 3px solid #fff;
    box-shadow: 0 0 0 3px #e9ecef;
}

.timeline-item:before {
    content: '';
    position: absolute;
    left: -28px;
    top: 12px;
    bottom: -20px;
    width: 2px;
    background-color: #e9ecef;
}

.timeline-item:last-child:before {
    display: none;
}

.timeline-title {
    margin-bottom: 5px;
    font-size: 1rem;
}

.timeline-text {
    margin-bottom: 10px;
    color: #6c757d;
}

.timeline-time {
    font-size: 0.875rem;
}

.badge-lg {
    font-size: 0.9rem;
    padding: 0.5rem 0.75rem;
}

/* Améliorations pour la présentation des documents DAJ/DPPG */
.table-responsive {
    border-radius: 0.375rem;
    box-shadow: 0 0.125rem 0.25rem rgba(0, 0, 0, 0.075);
}

.table-primary th {
    font-weight: 600;
    font-size: 0.9rem;
}

.document-stats-card {
    transition: transform 0.2s;
}

.document-stats-card:hover {
    transform: translateY(-2px);
}
</style>

<script>
// Fonction pour prévisualiser un document (DAJ/DPPG)
function previewDocument(documentId) {
    // Créer une modal pour prévisualiser le document
    const modal = document.createElement('div');
    modal.className = 'modal fade';
    modal.innerHTML = `
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="fas fa-eye"></i> Prévisualisation du document
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body text-center">
                    <div class="spinner-border text-primary" role="status">
                        <span class="visually-hidden">Chargement...</span>
                    </div>
                    <p class="mt-2">Chargement de la prévisualisation...</p>
                </div>
                <div class="modal-footer">
                    <a href="<?php echo url('modules/documents/download.php?id='); ?>${documentId}"
                       class="btn btn-primary">
                        <i class="fas fa-download"></i> Télécharger
                    </a>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Fermer</button>
                </div>
            </div>
        </div>
    `;

    document.body.appendChild(modal);
    const modalInstance = new bootstrap.Modal(modal);
    modalInstance.show();

    // Supprimer la modal quand elle est fermée
    modal.addEventListener('hidden.bs.modal', function () {
        document.body.removeChild(modal);
    });

    // Pour l'instant, on affiche juste un message
    setTimeout(() => {
        modal.querySelector('.modal-body').innerHTML = `
            <div class="alert alert-info">
                <i class="fas fa-info-circle"></i>
                <strong>Prévisualisation en cours de développement</strong><br>
                Cette fonctionnalité sera bientôt disponible. Utilisez le bouton "Télécharger" pour accéder au document.
            </div>
        `;
    }, 1000);
}
</script>

<?php require_once '../../includes/footer.php'; ?>