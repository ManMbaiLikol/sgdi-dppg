<?php
// Page de décision ministérielle finale
require_once '../../includes/auth.php';
require_once '../../modules/dossiers/functions.php';
require_once '../../includes/reprise_functions.php';
require_once '../../includes/workflow.php';

requireRole('cabinet');

$dossier_id = intval($_GET['id'] ?? 0);

// Récupérer le dossier
$sql = "SELECT d.*,
        DATE_FORMAT(d.date_creation, '%d/%m/%Y à %H:%i') as date_creation_format,
        DATE_FORMAT(d.date_modification, '%d/%m/%Y') as date_validation_format,
        u.nom as createur_nom, u.prenom as createur_prenom
        FROM dossiers d
        LEFT JOIN users u ON d.user_id = u.id
        WHERE d.id = ? AND d.statut = 'visa_directeur'";

$stmt = $pdo->prepare($sql);
$stmt->execute([$dossier_id]);
$dossier = $stmt->fetch();

if (!$dossier) {
    redirect(url('modules/ministre/dashboard.php'), 'Dossier non trouvé ou non disponible pour décision', 'error');
}

// Récupérer tous les visas
$sql_visas = "SELECT v.*, u.nom, u.prenom, u.role,
              DATE_FORMAT(v.date_visa, '%d/%m/%Y à %H:%i') as date_visa_format
              FROM visas v
              LEFT JOIN users u ON v.user_id = u.id
              WHERE v.dossier_id = ?
              ORDER BY v.date_visa ASC";

$stmt_visas = $pdo->prepare($sql_visas);
$stmt_visas->execute([$dossier_id]);
$visas = $stmt_visas->fetchAll();

// Traitement du formulaire : approuver, refuser (seul rejet définitif du circuit) ou renvoyer au Directeur.
// Statut, historique et notifications : moteur du circuit (includes/workflow.php).
// La publication au registre public est automatique : il affiche les dossiers « autorisés »
// avec leur décision (table decisions).
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = 'Token de sécurité invalide';
    } else {
        $transitions = ['approuve' => 'decision_approuver', 'refuse' => 'decision_refuser', 'renvoi' => 'renvoi_cabinet'];
        $decision = $_POST['decision'] ?? '';
        $reference = trim($_POST['reference'] ?? '');
        $observations = trim($_POST['observations'] ?? '');

        if (!isset($transitions[$decision])) {
            $error = 'Veuillez choisir : approuver, refuser ou renvoyer au Directeur.';
        } elseif ($decision !== 'renvoi' && $reference === '') {
            $error = 'La référence de l\'arrêté est obligatoire pour une décision.';
        } elseif ($decision === 'refuse' && $observations === '') {
            $error = 'Le motif du refus est obligatoire.';
        } else {
            $transaction_locale = !$pdo->inTransaction();
            try {
                if ($transaction_locale) {
                    $pdo->beginTransaction();
                }

                // Le moteur verrouille le dossier et vérifie qu'il attend bien la décision
                $r = executerTransition($transitions[$decision], $dossier_id, $_SESSION['user_id'], $_SESSION['user_role'],
                    $decision === 'renvoi' ? $observations : trim('Arrêté ' . $reference . ($observations !== '' ? ' — ' . $observations : '')));
                if (!$r['ok']) {
                    throw new RuntimeException($r['message']);
                }

                if ($decision !== 'renvoi') {
                    $pdo->prepare("INSERT INTO decisions (dossier_id, decision, reference_decision, motif, date_decision, autorite_decisionnaire)
                                   VALUES (?, ?, ?, ?, CURDATE(), 'Ministre de l''Eau et de l''Énergie')")
                        ->execute([$dossier_id, $decision, $reference, $observations !== '' ? $observations : null]);
                    $pdo->prepare('UPDATE dossiers SET numero_decision_ministerielle = ?, date_decision_ministerielle = CURDATE() WHERE id = ?')
                        ->execute([$reference, $dossier_id]);
                }

                // Reprise approuvée : la station existante continue sous ce dossier (nouvelle dénomination)
                if ($decision === 'approuve') {
                    repriseAppliquerApprobation($dossier, $reference, $_SESSION['user_id']);
                }

                if ($transaction_locale) {
                    $pdo->commit();
                }

                $messages = [
                    'approuve' => 'Implantation approuvée. Le dossier est publié au registre public.',
                    'refuse' => 'Implantation refusée. La décision est enregistrée.',
                    'renvoi' => 'Dossier renvoyé au Directeur pour complément.',
                ];
                redirect(url('modules/ministre/dashboard.php'), $messages[$decision], $decision === 'refuse' ? 'warning' : 'success');

            } catch (Exception $e) {
                if ($transaction_locale && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = $e instanceof RuntimeException ? $e->getMessage() : 'Erreur lors de l\'enregistrement de la décision : ' . $e->getMessage();
            }
        }
    }
}

$page_title = 'Décision ministérielle - ' . $dossier['numero'];
require_once '../../includes/ui.php';
require_once '../../includes/header.php';
?>

<div class="container-fluid">
    <?php echo uiEnteteDossier($dossier, 'Décision ministérielle'); ?>

    <div class="row">
        <div class="col-lg-8">
            <!-- Informations du dossier -->
            <div class="card mb-4">
                <div class="card-header bg-dark text-white">
                    <h5 class="mb-0">
                        <i class="fas fa-folder-open"></i>
                        Dossier <?php echo sanitize($dossier['numero']); ?>
                    </h5>
                </div>
                <div class="card-body">
                    <div class="alert alert-success">
                        <i class="fas fa-check-double"></i>
                        <strong>Dossier complet et validé</strong><br>
                        Ce dossier a reçu tous les visas requis et est prêt pour votre décision finale.
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <p><strong>Type d'infrastructure:</strong><br>
                               <span class="badge bg-secondary p-2">
                               <?php echo sanitize(getTypeInfrastructureLabel($dossier['type_infrastructure'])); ?> -
                               <?php echo sanitize(ucfirst($dossier['sous_type'])); ?>
                               </span>
                            </p>
                            <p><strong>Demandeur:</strong><br>
                               <?php echo sanitize($dossier['nom_demandeur']); ?>
                            </p>
                            <?php if ($dossier['operateur_proprietaire']): ?>
                            <p><strong>Opérateur:</strong><br>
                               <?php echo sanitize($dossier['operateur_proprietaire']); ?>
                            </p>
                            <?php endif; ?>
                            <p><strong>Localisation:</strong><br>
                               <?php echo sanitize(($dossier['ville'] ?? 'N/A') . ', ' . ($dossier['region'] ?? 'N/A')); ?>
                            </p>
                        </div>
                        <div class="col-md-6">
                            <p><strong>Créé par:</strong><br>
                               <?php echo sanitize($dossier['createur_prenom'] . ' ' . $dossier['createur_nom']); ?>
                            </p>
                            <p><strong>Date de création:</strong><br>
                               <?php echo $dossier['date_creation_format']; ?>
                            </p>
                            <p><strong>Date de validation:</strong><br>
                               <?php echo $dossier['date_validation_format']; ?>
                            </p>
                            <p><strong>Statut actuel:</strong><br>
                               <span class="badge bg-success">Validé - En attente décision</span>
                            </p>
                        </div>
                    </div>

                    <hr>

                    <div class="text-center">
                        <a href="<?php echo url('modules/dossiers/view.php?id=' . $dossier_id); ?>"
                           class="btn btn-info btn-lg" target="_blank">
                            <i class="fas fa-eye"></i> Consulter le dossier complet et les documents
                        </a>
                    </div>
                </div>
            </div>

            <!-- Formulaire de décision -->
            <div class="card">
                <div class="card-header bg-success text-white">
                    <h5 class="mb-0">
                        <i class="fas fa-gavel"></i>
                        Décision ministérielle
                    </h5>
                </div>
                <div class="card-body">
                    <?php if (isset($error)): ?>
                        <div class="alert alert-danger">
                            <i class="fas fa-exclamation-triangle"></i>
                            <?php echo sanitize($error); ?>
                        </div>
                    <?php endif; ?>

                    <form method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">

                        <div class="mb-4">
                            <label class="form-label"><strong>Votre décision finale *</strong></label>
                            <div class="row g-2">
                                <div class="col-md-4">
                                    <div class="form-check p-4 border border-success rounded h-100">
                                        <input class="form-check-input" type="radio" name="decision" value="approuve" id="approuve" required onchange="sgdiDecision(this.value)">
                                        <label class="form-check-label w-100" for="approuve">
                                            <i class="fas fa-check-double text-success fa-2x d-block mb-2"></i>
                                            <strong class="text-success">APPROUVER</strong><br>
                                            <small class="text-muted">L'implantation est autorisée et publiée au registre public</small>
                                        </label>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="form-check p-4 border border-danger rounded h-100">
                                        <input class="form-check-input" type="radio" name="decision" value="refuse" id="refuse" onchange="sgdiDecision(this.value)">
                                        <label class="form-check-label w-100" for="refuse">
                                            <i class="fas fa-ban text-danger fa-2x d-block mb-2"></i>
                                            <strong class="text-danger">REFUSER</strong><br>
                                            <small class="text-muted">L'implantation est refusée définitivement (motif obligatoire)</small>
                                        </label>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="form-check p-4 border border-warning rounded h-100">
                                        <input class="form-check-input" type="radio" name="decision" value="renvoi" id="renvoi" onchange="sgdiDecision(this.value)">
                                        <label class="form-check-label w-100" for="renvoi">
                                            <i class="fas fa-rotate-left text-warning fa-2x d-block mb-2"></i>
                                            <strong class="text-warning">RENVOYER</strong><br>
                                            <small class="text-muted">Retour au Directeur pour complément, sans décision</small>
                                        </label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="mb-3" id="bloc-reference">
                            <label for="reference" class="form-label"><strong>Référence de l'arrêté *</strong></label>
                            <input type="text" class="form-control" id="reference" name="reference"
                                   placeholder="Ex: N°123/MINEE/CAB/2024 du 05/10/2024" required>
                            <small class="text-muted">Numéro et date de l'arrêté ministériel</small>
                        </div>

                        <div class="mb-4">
                            <label for="observations" class="form-label"><strong id="libelle-observations">Observations</strong></label>
                            <textarea class="form-control" id="observations" name="observations" rows="4"
                                      placeholder="Motif du refus, conditions particulières, points à compléter…"></textarea>
                            <small class="text-muted" id="aide-observations">Conditions particulières, réserves, etc.</small>
                        </div>
                        <script>
                        // Référence exigée pour une décision ; motif exigé pour un refus ou un renvoi
                        function sgdiDecision(v) {
                            var ref = document.getElementById('reference'), obs = document.getElementById('observations');
                            document.getElementById('bloc-reference').hidden = (v === 'renvoi');
                            ref.required = (v !== 'renvoi');
                            obs.required = (v !== 'approuve');
                            document.getElementById('libelle-observations').textContent = v === 'approuve' ? 'Observations' : (v === 'refuse' ? 'Motif du refus *' : 'Points à compléter *');
                            document.getElementById('aide-observations').textContent = v === 'approuve' ? 'Conditions particulières, réserves, etc.' : 'Obligatoire : transmis au Directeur et inscrit à l\'historique.';
                        }
                        </script>

                        <div class="d-grid gap-2">
                            <button type="submit" class="btn btn-dark btn-lg">
                                <i class="fas fa-gavel"></i> Enregistrer la décision ministérielle
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <!-- Circuit complet -->
            <div class="card mb-3">
                <div class="card-header bg-secondary text-white">
                    <h5 class="mb-0">
                        <i class="fas fa-route"></i>
                        Circuit complet du dossier
                    </h5>
                </div>
                <div class="card-body">
                    <div class="timeline">
                        <?php
                        $circuit_complet = [
                            'chef_commission' => ['label' => 'Chef Commission', 'icon' => 'clipboard-check'],
                            'chef_service' => ['label' => 'Chef Service', 'icon' => 'user-tie'],
                            'sous_directeur' => ['label' => 'Sous-Directeur', 'icon' => 'user-tie'],
                            'directeur' => ['label' => 'Directeur DPPG', 'icon' => 'user-shield']
                        ];

                        foreach ($circuit_complet as $role => $info):
                            $visa_role = array_filter($visas, function($v) use ($role) {
                                return $v['role'] === $role;
                            });
                            $visa = reset($visa_role);
                        ?>
                        <div class="mb-3 pb-3 border-bottom">
                            <div class="d-flex align-items-start">
                                <?php if ($visa): ?>
                                    <i class="fas fa-<?php echo $info['icon']; ?> text-success fa-lg me-2 mt-1"></i>
                                    <div class="flex-grow-1">
                                        <strong><?php echo $info['label']; ?></strong>
                                        <span class="badge bg-success ms-2">Visé</span><br>
                                        <small class="text-muted"><?php echo $visa['date_visa_format']; ?></small>
                                        <?php if ($visa['observations']): ?>
                                            <p class="mt-1 mb-0 small text-muted">
                                                <em><?php echo sanitize($visa['observations']); ?></em>
                                            </p>
                                        <?php endif; ?>
                                    </div>
                                <?php else: ?>
                                    <i class="fas fa-<?php echo $info['icon']; ?> text-muted fa-lg me-2 mt-1"></i>
                                    <div class="flex-grow-1">
                                        <strong class="text-muted"><?php echo $info['label']; ?></strong><br>
                                        <small class="text-muted">Non effectué</small>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>

                        <div class="mt-3 p-3 bg-warning bg-opacity-10 rounded">
                            <i class="fas fa-gavel text-warning fa-lg me-2"></i>
                            <strong>Décision Ministre</strong>
                            <span class="badge bg-warning ms-2">En cours</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Aide à la décision -->
            <div class="card">
                <div class="card-header bg-info text-white">
                    <h5 class="mb-0">
                        <i class="fas fa-info-circle"></i>
                        Aide à la décision
                    </h5>
                </div>
                <div class="card-body">
                    <p class="small"><strong>Points de vérification:</strong></p>
                    <ul class="small">
                        <li>✓ Tous les visas accordés</li>
                        <li>✓ Documents complets</li>
                        <li>✓ Inspection réalisée</li>
                        <li>✓ Analyse juridique favorable</li>
                        <li>✓ Paiement effectué</li>
                    </ul>

                    <hr>

                    <p class="small mb-0">
                        <i class="fas fa-lightbulb text-warning"></i>
                        <strong>Note:</strong> En cas d'approbation, le dossier sera automatiquement publié
                        dans le registre public des infrastructures pétrolières.
                    </p>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once '../../includes/footer.php'; ?>
