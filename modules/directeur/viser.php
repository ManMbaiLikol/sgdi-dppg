<?php
// Page de visa final - Directeur DPPG
require_once '../../includes/auth.php';
require_once '../../modules/dossiers/functions.php';
require_once '../../includes/workflow.php';

requireRole('directeur');

$dossier_id = intval($_GET['id'] ?? 0);

// Récupérer le dossier
$sql = "SELECT d.*,
        DATE_FORMAT(d.date_creation, '%d/%m/%Y à %H:%i') as date_creation_format,
        u.nom as createur_nom, u.prenom as createur_prenom
        FROM dossiers d
        LEFT JOIN users u ON d.user_id = u.id
        WHERE d.id = ? AND d.statut = 'visa_sous_directeur'";

$stmt = $pdo->prepare($sql);
$stmt->execute([$dossier_id]);
$dossier = $stmt->fetch();

if (!$dossier) {
    redirect(url('modules/directeur/dashboard.php'), 'Dossier non trouvé ou non disponible pour visa', 'error');
}

// Récupérer l'historique complet des visas
$sql_visas = "SELECT v.*, u.nom, u.prenom, u.role,
              DATE_FORMAT(v.date_visa, '%d/%m/%Y à %H:%i') as date_visa_format
              FROM visas v
              LEFT JOIN users u ON v.user_id = u.id
              WHERE v.dossier_id = ?
              ORDER BY v.date_visa ASC";

$stmt_visas = $pdo->prepare($sql_visas);
$stmt_visas->execute([$dossier_id]);
$visas = $stmt_visas->fetchAll();

// Traitement du formulaire : visa et transmission au Ministre, ou renvoi (au Sous-Directeur ou
// directement au Chef de Service). Seul le Ministre rejette un dossier.
// Statut, visa, historique et notifications : moteur du circuit (includes/workflow.php).
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = 'Token de sécurité invalide';
    } else {
        $transitions = [
            'approuve' => 'visa_directeur',
            'renvoi_sous_directeur' => 'renvoi_directeur',
            'renvoi_chef_service' => 'renvoi_directeur_chef_service',
        ];
        $messages = [
            'approuve' => 'Visa apposé. Le dossier est transmis au Cabinet du Ministre pour décision.',
            'renvoi_sous_directeur' => 'Dossier renvoyé au Sous-Directeur, avec vos observations.',
            'renvoi_chef_service' => 'Dossier renvoyé au Chef de Service, avec vos observations.',
        ];
        $action = $_POST['action'] ?? '';
        if (!isset($transitions[$action])) {
            $error = 'Veuillez choisir : apposer le visa ou renvoyer le dossier.';
        } else {
            $r = executerTransition($transitions[$action], $dossier_id, $_SESSION['user_id'], $_SESSION['user_role'], trim($_POST['observations'] ?? ''));
            if ($r['ok']) {
                redirect(url('modules/directeur/dashboard.php'), $messages[$action], $action === 'approuve' ? 'success' : 'info');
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
    <?php echo uiEnteteDossier($dossier, 'Visa du Directeur (3/3)'); ?>

    <div class="row">
        <div class="col-lg-8">
            <!-- Informations du dossier -->
            <div class="card mb-4">
                <div class="card-header bg-primary text-white">
                    <h5 class="mb-0">
                        <i class="fas fa-folder-open"></i>
                        Dossier <?php echo sanitize($dossier['numero']); ?>
                    </h5>
                </div>
                <div class="card-body">
                    <div class="alert alert-info">
                        <i class="fas fa-info-circle"></i>
                        <strong>Important:</strong> Ce dossier a déjà reçu les visas du Chef de Service et du Sous-Directeur.
                        Votre visa est le dernier avant la transmission pour décision ministérielle.
                    </div>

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
                               <span class="badge bg-primary">En attente visa Directeur (3/3)</span>
                            </p>
                        </div>
                    </div>

                    <hr>

                    <div class="text-center">
                        <a href="<?php echo url('modules/dossiers/view.php?id=' . $dossier_id); ?>"
                           class="btn btn-info btn-lg" target="_blank">
                            <i class="fas fa-eye"></i> Consulter le dossier complet
                        </a>
                    </div>
                </div>
            </div>

            <!-- Formulaire de visa -->
            <div class="card">
                <div class="card-header bg-success text-white">
                    <h5 class="mb-0">
                        <i class="fas fa-stamp"></i>
                        Apposer votre visa final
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
                            <label class="form-label"><strong>Votre décision finale *</strong></label>
                            <div class="form-check mb-2 p-3 border rounded">
                                <input class="form-check-input" type="radio" name="action" value="approuve" id="approuve" required>
                                <label class="form-check-label" for="approuve">
                                    <i class="fas fa-check-circle text-success fa-lg"></i>
                                    <strong class="text-success">Apposer le visa et transmettre au Ministre</strong><br>
                                    <small class="text-muted">Le dossier part au Cabinet pour la décision ministérielle</small>
                                </label>
                            </div>
                            <div class="form-check mb-2 p-3 border rounded">
                                <input class="form-check-input" type="radio" name="action" value="renvoi_sous_directeur" id="renvoi_sd">
                                <label class="form-check-label" for="renvoi_sd">
                                    <i class="fas fa-rotate-left text-warning fa-lg"></i>
                                    <strong class="text-warning">Renvoyer au Sous-Directeur</strong><br>
                                    <small class="text-muted">Le Sous-Directeur revoit le dossier et le vise à nouveau</small>
                                </label>
                            </div>
                            <div class="form-check p-3 border rounded">
                                <input class="form-check-input" type="radio" name="action" value="renvoi_chef_service" id="renvoi_cs">
                                <label class="form-check-label" for="renvoi_cs">
                                    <i class="fas fa-backward text-warning fa-lg"></i>
                                    <strong class="text-warning">Renvoyer au Chef de Service</strong><br>
                                    <small class="text-muted">Retour direct au Chef de Service ; le Sous-Directeur est informé</small>
                                </label>
                            </div>
                            <p class="small text-muted mt-2 mb-0">
                                <i class="fas fa-info-circle"></i> Le rejet définitif d'un dossier relève du seul Ministre.
                            </p>
                        </div>

                        <div class="mb-3">
                            <label for="observations" class="form-label"><strong>Observations</strong></label>
                            <textarea class="form-control" id="observations" name="observations" rows="5"
                                      placeholder="Vos observations sur ce dossier..."></textarea>
                            <small class="text-muted">Obligatoires en cas de renvoi.</small>
                        </div>

                        <div class="d-grid gap-2">
                            <button type="submit" class="btn btn-primary btn-lg">
                                <i class="fas fa-stamp"></i> Enregistrer mon visa final
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <!-- Circuit de visa -->
            <div class="card mb-3">
                <div class="card-header bg-secondary text-white">
                    <h5 class="mb-0">
                        <i class="fas fa-route"></i>
                        Circuit de visa
                    </h5>
                </div>
                <div class="card-body">
                    <div class="timeline">
                        <?php
                        $circuit = [
                            'chef_commission' => 'Chef Commission',
                            'chef_service' => 'Chef Service',
                            'sous_directeur' => 'Sous-Directeur',
                            'directeur' => 'Directeur (vous)'
                        ];

                        foreach ($circuit as $role => $label):
                            $visa_role = array_filter($visas, function($v) use ($role) {
                                return $v['role'] === $role;
                            });
                            $visa = reset($visa_role);
                        ?>
                        <div class="mb-3">
                            <div class="d-flex align-items-center">
                                <?php if ($visa): ?>
                                    <i class="fas fa-check-circle text-success fa-lg me-2"></i>
                                    <div>
                                        <strong><?php echo $label; ?></strong><br>
                                        <small class="text-success">
                                            <?php echo ucfirst($visa['action']); ?> le <?php echo $visa['date_visa_format']; ?>
                                        </small>
                                    </div>
                                <?php elseif ($role === 'directeur'): ?>
                                    <i class="fas fa-hourglass-half text-warning fa-lg me-2"></i>
                                    <div>
                                        <strong><?php echo $label; ?></strong><br>
                                        <small class="text-warning">En attente</small>
                                    </div>
                                <?php else: ?>
                                    <i class="fas fa-circle text-muted fa-lg me-2"></i>
                                    <div>
                                        <strong class="text-muted"><?php echo $label; ?></strong><br>
                                        <small class="text-muted">Non effectué</small>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- Historique détaillé des visas -->
            <div class="card">
                <div class="card-header bg-info text-white">
                    <h5 class="mb-0">
                        <i class="fas fa-history"></i>
                        Historique détaillé
                    </h5>
                </div>
                <div class="card-body">
                    <?php if (empty($visas)): ?>
                        <p class="text-muted">Aucun visa enregistré.</p>
                    <?php else: ?>
                        <?php foreach ($visas as $visa): ?>
                            <div class="border-bottom mb-3 pb-3">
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
                                            <p class="mt-2 mb-0 small bg-light p-2 rounded">
                                                <em><?php echo sanitize($visa['observations']); ?></em>
                                            </p>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once '../../includes/footer.php'; ?>
