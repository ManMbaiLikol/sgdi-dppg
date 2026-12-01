<?php
// Page de visa - Sous-Directeur
require_once '../../includes/auth.php';
require_once '../../modules/dossiers/functions.php';
require_once '../../includes/workflow.php';

requireRole('sous_directeur');

$dossier_id = intval($_GET['id'] ?? 0);

// Récupérer le dossier
$sql = "SELECT d.*,
        DATE_FORMAT(d.date_creation, '%d/%m/%Y à %H:%i') as date_creation_format,
        u.nom as createur_nom, u.prenom as createur_prenom
        FROM dossiers d
        LEFT JOIN users u ON d.user_id = u.id
        WHERE d.id = ? AND d.statut = 'visa_chef_service'";

$stmt = $pdo->prepare($sql);
$stmt->execute([$dossier_id]);
$dossier = $stmt->fetch();

if (!$dossier) {
    redirect(url('modules/sous_directeur/dashboard.php'), 'Dossier non trouvé ou non disponible pour visa', 'error');
}

// Récupérer l'historique des visas
$sql_visas = "SELECT v.*, u.nom, u.prenom, u.role,
              DATE_FORMAT(v.date_visa, '%d/%m/%Y à %H:%i') as date_visa_format
              FROM visas v
              LEFT JOIN users u ON v.user_id = u.id
              WHERE v.dossier_id = ?
              ORDER BY v.date_visa ASC";

$stmt_visas = $pdo->prepare($sql_visas);
$stmt_visas->execute([$dossier_id]);
$visas = $stmt_visas->fetchAll();

// Traitement du formulaire : visa ou renvoi au Chef de Service (seul le Ministre rejette un dossier).
// Statut, visa, historique et notifications : moteur du circuit (includes/workflow.php).
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = 'Token de sécurité invalide';
    } else {
        $transitions = ['approuve' => 'visa_sous_directeur', 'demande_modification' => 'renvoi_sous_directeur'];
        $action = $_POST['action'] ?? '';
        if (!isset($transitions[$action])) {
            $error = 'Veuillez choisir : apposer le visa ou renvoyer au Chef de Service.';
        } else {
            $r = executerTransition($transitions[$action], $dossier_id, $_SESSION['user_id'], $_SESSION['user_role'], trim($_POST['observations'] ?? ''));
            if ($r['ok']) {
                redirect(url('modules/sous_directeur/dashboard.php'),
                    $action === 'approuve' ? 'Visa apposé. Le dossier est transmis au Directeur.' : 'Dossier renvoyé au Chef de Service, avec vos observations.',
                    $action === 'approuve' ? 'success' : 'info');
            }
            $error = $r['message'];
        }
    }
}

$page_title = 'Viser le dossier ' . $dossier['numero'];
require_once '../../includes/ui.php';
require_once '../../includes/header.php';
?>

<div class="container-fluid">
    <?php echo uiEnteteDossier($dossier, 'Visa du Sous-Directeur (2/3)'); ?>

    <div class="row">
        <div class="col-lg-8">
            <!-- Informations du dossier -->
            <div class="card mb-4">
                <div class="card-header bg-warning text-white">
                    <h5 class="mb-0">
                        <i class="fas fa-folder-open"></i>
                        Dossier <?php echo sanitize($dossier['numero']); ?>
                    </h5>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <p><strong>Type:</strong><br>
                               <?php echo sanitize(getTypeInfrastructureLabel($dossier['type_infrastructure'])); ?> -
                               <?php echo sanitize(ucfirst($dossier['sous_type'])); ?>
                            </p>
                            <p><strong>Demandeur:</strong><br>
                               <?php echo sanitize($dossier['nom_demandeur']); ?>
                            </p>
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
                            <p><strong>Statut actuel:</strong><br>
                               <span class="badge bg-warning">En attente visa Sous-Directeur</span>
                            </p>
                        </div>
                    </div>

                    <hr>

                    <div class="text-center">
                        <a href="<?php echo url('modules/dossiers/view.php?id=' . $dossier_id); ?>"
                           class="btn btn-info" target="_blank">
                            <i class="fas fa-eye"></i> Voir le dossier complet
                        </a>
                    </div>
                </div>
            </div>

            <!-- Formulaire de visa -->
            <div class="card">
                <div class="card-header bg-primary text-white">
                    <h5 class="mb-0">
                        <i class="fas fa-stamp"></i>
                        Apposer votre visa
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

                        <div class="mb-3">
                            <label class="form-label"><strong>Votre décision *</strong></label>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="action" value="approuve" id="approuve" required>
                                <label class="form-check-label" for="approuve">
                                    <i class="fas fa-check-circle text-success"></i>
                                    <strong>Apposer le visa</strong> - Le dossier passe au Directeur pour le visa final
                                </label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="action" value="demande_modification" id="modification">
                                <label class="form-check-label" for="modification">
                                    <i class="fas fa-rotate-left text-warning"></i>
                                    <strong>Renvoyer au Chef de Service</strong> - Pour complément ou correction
                                </label>
                            </div>
                            <p class="small text-muted mt-2 mb-0">
                                <i class="fas fa-info-circle"></i> Le rejet définitif d'un dossier relève du seul Ministre.
                            </p>
                        </div>

                        <div class="mb-3">
                            <label for="observations" class="form-label"><strong>Observations</strong></label>
                            <textarea class="form-control" id="observations" name="observations" rows="4"
                                      placeholder="Vos observations sur ce dossier..."></textarea>
                            <small class="text-muted">Obligatoires en cas de renvoi.</small>
                        </div>

                        <div class="d-grid gap-2">
                            <button type="submit" class="btn btn-warning btn-lg">
                                <i class="fas fa-stamp"></i> Enregistrer mon visa
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <!-- Historique des visas -->
            <div class="card">
                <div class="card-header bg-secondary text-white">
                    <h5 class="mb-0">
                        <i class="fas fa-history"></i>
                        Historique des visas
                    </h5>
                </div>
                <div class="card-body">
                    <?php if (empty($visas)): ?>
                        <p class="text-muted">Aucun visa enregistré pour ce dossier.</p>
                    <?php else: ?>
                        <div class="timeline">
                            <?php foreach ($visas as $visa): ?>
                                <div class="timeline-item mb-3">
                                    <div class="d-flex">
                                        <div class="me-2">
                                            <?php if ($visa['action'] === 'approuve'): ?>
                                                <i class="fas fa-check-circle text-success fa-lg"></i>
                                            <?php elseif ($visa['action'] === 'rejete'): ?>
                                                <i class="fas fa-times-circle text-danger fa-lg"></i>
                                            <?php else: ?>
                                                <i class="fas fa-edit text-warning fa-lg"></i>
                                            <?php endif; ?>
                                        </div>
                                        <div>
                                            <strong><?php echo sanitize(getRoleLabel($visa['role'])); ?></strong><br>
                                            <small><?php echo sanitize($visa['prenom'] . ' ' . $visa['nom']); ?></small><br>
                                            <small class="text-muted"><?php echo $visa['date_visa_format']; ?></small>
                                            <?php if ($visa['observations']): ?>
                                                <p class="mt-1 mb-0 small">
                                                    <em><?php echo sanitize($visa['observations']); ?></em>
                                                </p>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once '../../includes/footer.php'; ?>
