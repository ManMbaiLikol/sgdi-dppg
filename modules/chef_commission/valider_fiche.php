<?php
require_once '../../includes/auth.php';
require_once 'functions.php';
require_once '../fiche_inspection/functions.php';

require_once '../../includes/workflow.php';

// Chef de commission : rôle de compte OU président de la commission (vérifié plus bas sur ce dossier)
exigerChefDeCommission();

$fiche_id = $_GET['fiche_id'] ?? null;

// Les messages passent par redirect() : seuls les messages « flash » sont affichés par l'en-tête
if (!$fiche_id) {
    redirect(url('modules/chef_commission/valider_inspections.php'), 'Fiche non spécifiée.', 'error');
}

// Récupérer la fiche
$fiche = getFicheInspectionById($fiche_id);

if (!$fiche) {
    redirect(url('modules/chef_commission/valider_inspections.php'), 'Fiche introuvable.', 'error');
}

// Vérifier que le chef de commission est bien assigné
$sql = "SELECT id FROM commissions WHERE dossier_id = ? AND chef_commission_id = ?";
$stmt = $pdo->prepare($sql);
$stmt->execute([$fiche['dossier_id'], $_SESSION['user_id']]);
$commission = $stmt->fetch();

if (!$commission) {
    redirect(url('modules/chef_commission/valider_inspections.php'), 'Vous ne présidez pas la commission de ce dossier.', 'error');
}

// Traitement approbation/rejet
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $page_fiche = url("modules/chef_commission/valider_fiche.php?fiche_id=" . (int) $fiche_id);
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        redirect($page_fiche, 'Le formulaire a expiré, veuillez réessayer.', 'error');
    }

    // Réutilise une transaction déjà ouverte (même règle que le moteur du circuit)
    $transaction_locale = !$pdo->inTransaction();
    try {
        if ($transaction_locale) {
            $pdo->beginTransaction();
        }

        if (isset($_POST['approuver'])) {
            approuverInspection($fiche_id, $_SESSION['user_id'], $_POST['commentaires'] ?? '');
            $message = 'Inspection approuvée. Le dossier est transmis au Chef de Service pour visa.';
        } elseif (isset($_POST['rejeter'])) {
            $motif = trim($_POST['motif'] ?? '');
            if ($motif === '') {
                throw new Exception('Le motif du renvoi est obligatoire.');
            }
            rejeterInspection($fiche_id, $_SESSION['user_id'], $motif);
            $message = 'Fiche renvoyée à l\'inspecteur, qui a été prévenu et peut la corriger.';
        } else {
            throw new Exception('Action inconnue.');
        }

        if ($transaction_locale) {
            $pdo->commit();
        }
        redirect(url('modules/chef_commission/valider_inspections.php'), $message, 'success');

    } catch (Exception $e) {
        if ($transaction_locale && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Erreur validation chef commission: " . $e->getMessage());
        redirect($page_fiche, $e->getMessage(), 'error');
    }
}

// Récupérer les données de la fiche
$cuves = getCuvesFiche($fiche_id);
$pompes = getPompesFiche($fiche_id);
$distances_edifices = getDistancesEdifices($fiche_id);
$distances_stations = getDistancesStations($fiche_id);

// Organiser par direction
$edifices_par_direction = [];
$stations_par_direction = [];
foreach ($distances_edifices as $de) {
    $edifices_par_direction[$de['direction']] = $de;
}
foreach ($distances_stations as $ds) {
    $stations_par_direction[$ds['direction']] = $ds;
}

// Historique des validations
$historique = getHistoriqueValidations($fiche_id);

$pageTitle = "Valider inspection - " . $fiche['dossier_numero'];
include '../../includes/header.php';
?>

<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="h3 mb-2">
                <i class="fas fa-clipboard-check"></i>
                Validation d'inspection
            </h1>
            <p class="text-muted">Dossier N° <?php echo htmlspecialchars($fiche['dossier_numero']); ?></p>
        </div>
        <div>
            <a href="<?php echo url('modules/chef_commission/valider_inspections.php'); ?>" class="btn btn-secondary">
                <i class="fas fa-arrow-left"></i> Retour à la liste
            </a>
        </div>
    </div>

    <!-- Alert mode consultation -->
    <div class="alert alert-info mb-4">
        <i class="fas fa-info-circle"></i>
        <strong>Mode consultation</strong> - Vous examinez cette fiche d'inspection pour décision (approbation ou rejet).
        La fiche a été validée par l'inspecteur le <?php echo date('d/m/Y à H:i', strtotime($fiche['date_validation'])); ?>.
    </div>

    <!-- Historique des validations -->
    <?php if (!empty($historique)): ?>
    <div class="card mb-4 border-warning">
        <div class="card-header bg-warning text-white">
            <h5 class="mb-0">
                <i class="fas fa-history"></i>
                Historique des validations
            </h5>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-sm">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Chef de commission</th>
                            <th>Décision</th>
                            <th>Commentaires</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($historique as $h): ?>
                        <tr>
                            <td><?php echo date('d/m/Y H:i', strtotime($h['date_validation'])); ?></td>
                            <td><?php echo htmlspecialchars($h['prenom'] . ' ' . $h['nom']); ?></td>
                            <td>
                                <?php if ($h['decision'] === 'approuve'): ?>
                                    <span class="badge bg-success">Approuvé</span>
                                <?php else: ?>
                                    <span class="badge bg-danger">Rejeté</span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo htmlspecialchars($h['commentaires']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Contenu de la fiche (lecture seule) -->
    <div class="card mb-4">
        <div class="card-header bg-primary text-white">
            <h5 class="mb-0">1. INFORMATIONS GÉNÉRALES</h5>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="col-md-6 mb-3">
                    <label class="form-label fw-bold">Type d'infrastructure</label>
                    <p class="form-control-plaintext"><?php echo htmlspecialchars($fiche['type_infrastructure'] ?? '-'); ?></p>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label fw-bold">Raison sociale</label>
                    <p class="form-control-plaintext"><?php echo htmlspecialchars($fiche['raison_sociale'] ?? '-'); ?></p>
                </div>
            </div>
            <div class="row">
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold">Téléphone</label>
                    <p class="form-control-plaintext"><?php echo htmlspecialchars($fiche['telephone'] ?? '-'); ?></p>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-bold">Email</label>
                    <p class="form-control-plaintext"><?php echo htmlspecialchars($fiche['email'] ?? '-'); ?></p>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label fw-bold">Localisation</label>
                    <p class="form-control-plaintext">
                        <?php
                        $loc = [];
                        if ($fiche['ville']) $loc[] = $fiche['ville'];
                        if ($fiche['quartier']) $loc[] = $fiche['quartier'];
                        if ($fiche['rue']) $loc[] = $fiche['rue'];
                        echo htmlspecialchars(implode(', ', $loc) ?: '-');
                        ?>
                    </p>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header bg-primary text-white">
            <h5 class="mb-0">2. GÉO-RÉFÉRENCEMENT</h5>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="col-md-3">
                    <label class="form-label fw-bold">Latitude</label>
                    <p class="form-control-plaintext"><?php echo htmlspecialchars($fiche['latitude'] ?? '-'); ?></p>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold">Longitude</label>
                    <p class="form-control-plaintext"><?php echo htmlspecialchars($fiche['longitude'] ?? '-'); ?></p>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold">Heure GMT</label>
                    <p class="form-control-plaintext"><?php echo htmlspecialchars($fiche['heure_gmt'] ?? '-'); ?></p>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold">Heure locale</label>
                    <p class="form-control-plaintext"><?php echo htmlspecialchars($fiche['heure_locale'] ?? '-'); ?></p>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header bg-primary text-white">
            <h5 class="mb-0">3. INSTALLATIONS - CUVES</h5>
        </div>
        <div class="card-body">
            <?php if (empty($cuves)): ?>
                <p class="text-muted">Aucune cuve renseignée</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-bordered">
                        <thead>
                            <tr>
                                <th>N°</th>
                                <th>Produit</th>
                                <th>Type</th>
                                <th>Capacité (L)</th>
                                <th>Nombre</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($cuves as $cuve): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($cuve['numero']); ?></td>
                                <td>
                                    <?php
                                    echo htmlspecialchars(ucfirst($cuve['produit']));
                                    if ($cuve['produit'] === 'autre' && $cuve['produit_autre']) {
                                        echo ' (' . htmlspecialchars($cuve['produit_autre']) . ')';
                                    }
                                    ?>
                                </td>
                                <td><?php echo htmlspecialchars(str_replace('_', ' ', $cuve['type_cuve'])); ?></td>
                                <td><?php echo htmlspecialchars(number_format($cuve['capacite'], 2, ',', ' ')); ?> L</td>
                                <td><?php echo htmlspecialchars($cuve['nombre']); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header bg-primary text-white">
            <h5 class="mb-0">4. INSTALLATIONS - POMPES</h5>
        </div>
        <div class="card-body">
            <?php if (empty($pompes)): ?>
                <p class="text-muted">Aucune pompe renseignée</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-bordered">
                        <thead>
                            <tr>
                                <th>N°</th>
                                <th>Produit</th>
                                <th>Marque</th>
                                <th>Débit nominal (L/min)</th>
                                <th>Nombre</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($pompes as $pompe): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($pompe['numero']); ?></td>
                                <td>
                                    <?php
                                    echo htmlspecialchars(ucfirst($pompe['produit']));
                                    if ($pompe['produit'] === 'autre' && $pompe['produit_autre']) {
                                        echo ' (' . htmlspecialchars($pompe['produit_autre']) . ')';
                                    }
                                    ?>
                                </td>
                                <td><?php echo htmlspecialchars($pompe['marque'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars(number_format($pompe['debit_nominal'], 2, ',', ' ')); ?> L/min</td>
                                <td><?php echo htmlspecialchars($pompe['nombre']); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header bg-primary text-white">
            <h5 class="mb-0">5. OBSERVATIONS GÉNÉRALES</h5>
        </div>
        <div class="card-body">
            <p class="form-control-plaintext"><?php echo nl2br(htmlspecialchars($fiche['observations_generales'] ?? 'Aucune observation')); ?></p>
        </div>
    </div>

    <?php
    // Ce que le moteur du circuit permet maintenant sur ce dossier
    $stmt_d = $pdo->prepare('SELECT * FROM dossiers WHERE id = ?');
    $stmt_d->execute([$fiche['dossier_id']]);
    $dossier_courant = $stmt_d->fetch(PDO::FETCH_ASSOC);
    $controle_valider = peutExecuterTransition('valider_inspection', $dossier_courant, $_SESSION['user_id'], $_SESSION['user_role']);
    $controle_renvoyer = peutExecuterTransition('renvoyer_inspection', $dossier_courant, $_SESSION['user_id'], $_SESSION['user_role']);
    ?>
    <?php if ($controle_valider !== true && $controle_renvoyer !== true): ?>
    <div class="alert alert-info">
        <i class="fas fa-info-circle"></i>
        Aucune décision n'est attendue de vous sur ce dossier : <?php echo htmlspecialchars($controle_renvoyer); ?>
    </div>
    <?php else: ?>
    <?php if ($controle_valider !== true): ?>
    <div class="alert alert-warning">
        <i class="fas fa-triangle-exclamation"></i>
        <strong>Approbation impossible pour l'instant :</strong> <?php echo htmlspecialchars($controle_valider); ?>
        Vous pouvez en revanche renvoyer la fiche à l'inspecteur.
    </div>
    <?php endif; ?>
    <!-- Formulaire de décision -->
    <div class="card border-warning">
        <div class="card-header bg-warning text-white">
            <h5 class="mb-0">
                <i class="fas fa-gavel"></i>
                Votre décision
            </h5>
        </div>
        <div class="card-body">
            <form method="post" action="<?php echo url("modules/chef_commission/valider_fiche.php?fiche_id=$fiche_id"); ?>" id="decisionForm">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">

                <div class="mb-4">
                    <label class="form-label fw-bold">Commentaires (optionnel pour approbation)</label>
                    <textarea name="commentaires" class="form-control" rows="3" placeholder="Vos commentaires sur cette inspection..."></textarea>
                    <small class="text-muted">Ces commentaires seront visibles dans l'historique du dossier</small>
                </div>

                <div class="mb-4" id="motifRejetDiv" style="display: none;">
                    <label class="form-label fw-bold text-danger">Motif de rejet <span class="text-danger">*</span></label>
                    <textarea name="motif" class="form-control border-danger" rows="4" placeholder="Expliquez pourquoi vous rejetez cette inspection (obligatoire)..."></textarea>
                    <small class="text-danger">Le motif sera transmis à l'inspecteur qui devra corriger la fiche</small>
                </div>

                <div class="d-flex justify-content-between">
                    <a href="<?php echo url('modules/chef_commission/valider_inspections.php'); ?>" class="btn btn-secondary">
                        <i class="fas fa-times"></i> Annuler
                    </a>
                    <div>
                        <button type="button" class="btn btn-danger me-2" id="btnRejeter">
                            <i class="fas fa-times-circle"></i> Rejeter l'inspection
                        </button>
                        <button type="button" class="btn btn-success" id="btnApprouver"<?php echo $controle_valider !== true ? ' disabled' : ''; ?>>
                            <i class="fas fa-check-circle"></i> Approuver l'inspection
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const btnApprouver = document.getElementById('btnApprouver');
    const btnRejeter = document.getElementById('btnRejeter');
    const motifDiv = document.getElementById('motifRejetDiv');
    const form = document.getElementById('decisionForm');
    if (!form) return; // aucune décision attendue sur ce dossier

    btnApprouver.addEventListener('click', function() {
        if (confirm('Êtes-vous sûr de vouloir APPROUVER cette inspection ? Le dossier passera au circuit de visa.')) {
            // Cacher le motif de rejet
            motifDiv.style.display = 'none';
            // Ajouter un champ caché pour indiquer l'approbation
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'approuver';
            input.value = '1';
            form.appendChild(input);
            form.submit();
        }
    });

    btnRejeter.addEventListener('click', function() {
        // Afficher le champ motif
        motifDiv.style.display = 'block';
        // Scroller vers le motif
        motifDiv.scrollIntoView({ behavior: 'smooth', block: 'center' });

        // Attendre un peu puis demander confirmation
        setTimeout(function() {
            const motif = document.querySelector('textarea[name="motif"]').value.trim();
            if (!motif) {
                alert('Le motif de rejet est obligatoire. Veuillez expliquer pourquoi vous rejetez cette inspection.');
                return;
            }

            if (confirm('Êtes-vous sûr de vouloir REJETER cette inspection ?\n\nL\'inspecteur devra corriger la fiche selon votre motif : "' + motif + '"')) {
                // Ajouter un champ caché pour indiquer le rejet
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'rejeter';
                input.value = '1';
                form.appendChild(input);
                form.submit();
            }
        }, 500);
    });
});
</script>

<?php include '../../includes/footer.php'; ?>
