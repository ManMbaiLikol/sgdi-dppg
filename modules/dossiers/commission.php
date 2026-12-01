<?php
// Constitution de commission - SGDI MVP (Étape 2)
require_once '../../includes/auth.php';
require_once 'functions.php';

// Seul le Chef de Service SDTD peut constituer les commissions
requireRole('chef_service');

$dossier_id = intval($_GET['id'] ?? 0);
if (!$dossier_id) {
    redirect(url('modules/dossiers/list.php'), 'Dossier non spécifié', 'error');
}

$dossier = getDossierById($dossier_id);
if (!$dossier) {
    redirect(url('modules/dossiers/list.php'), 'Dossier introuvable', 'error');
}

// Vérifier si le dossier peut avoir une commission
// « paye » : paiement anticipé, la commission est constituée après coup (force majeure, dossier avancé)
$deja_paye = $dossier['statut'] === 'paye';
if (!in_array($dossier['statut'], ['brouillon', 'cree', 'en_cours', 'note_transmise', 'paye'])) {
    redirect(url('modules/dossiers/view.php?id=' . $dossier_id),
            'Ce dossier n\'est pas au stade de constitution de commission', 'error');
}

// Vérifier si une commission existe déjà
$sql_check = "SELECT id FROM commissions WHERE dossier_id = ?";
$stmt_check = $pdo->prepare($sql_check);
$stmt_check->execute([$dossier_id]);
if ($stmt_check->fetch()) {
    redirect(url('modules/dossiers/view.php?id=' . $dossier_id),
            'Une commission a déjà été constituée pour ce dossier', 'error');
}

// Récupérer les membres disponibles
$cadres_dppg = getUsersByRole('cadre_dppg');
$cadres_daj = getUsersByRole('cadre_daj');

// Chef de commission peut être : Chef de Commission, Chef Service ou Sous-Directeur
$chefs_directeurs = array_merge(
    getUsersByRole('chef_commission'),
    getUsersByRole('chef_service'),
    getUsersByRole('sous_directeur')
);

// Ajouter BANA ESSAMA Joseph (billeteur) qui peut aussi être chef de commission
$sql_bana = "SELECT id, username, email, nom, prenom, telephone, role
             FROM users
             WHERE nom = 'BANA ESSAMA' AND prenom = 'Joseph' AND actif = 1";
$stmt_bana = $pdo->prepare($sql_bana);
$stmt_bana->execute();
$bana_user = $stmt_bana->fetch();
if ($bana_user) {
    // Vérifier qu'il n'est pas déjà dans la liste
    $already_in_list = false;
    foreach ($chefs_directeurs as $chef) {
        if ($chef['id'] == $bana_user['id']) {
            $already_in_list = true;
            break;
        }
    }
    if (!$already_in_list) {
        $chefs_directeurs[] = $bana_user;
    }
}

// Le chef de service actuel peut aussi être chef de commission
// Donc on ne le retire pas de la liste

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Token de sécurité invalide';
    } else {
        $chef_commission_id = intval($_POST['chef_commission_id'] ?? 0);
        $chef_commission_role = cleanInput($_POST['chef_commission_role'] ?? '');
        $cadre_dppg_id = intval($_POST['cadre_dppg_id'] ?? 0);
        $cadre_daj_id = intval($_POST['cadre_daj_id'] ?? 0);

        // Le Chef de Service SDTD doit désigner un chef de commission
        if (!$chef_commission_id || !$chef_commission_role) {
            $errors[] = 'Sélection du chef de commission requise';
        }

        if (!$cadre_dppg_id) {
            $errors[] = 'Sélection du cadre DPPG requise';
        }

        if (!$cadre_daj_id) {
            $errors[] = 'Sélection du cadre DAJ requise';
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();

                // Vérifier que le role est valide
                $valid_roles = ['chef_service', 'chef_commission', 'sous_directeur', 'directeur', 'billeteur'];
                if (!in_array($chef_commission_role, $valid_roles)) {
                    throw new Exception("Rôle invalide: '$chef_commission_role'. Rôles acceptés: " . implode(', ', $valid_roles));
                }

                // Créer la commission
                $sql = "INSERT INTO commissions (dossier_id, chef_commission_id, chef_commission_role, cadre_dppg_id, cadre_daj_id)
                        VALUES (?, ?, ?, ?, ?)";

                $stmt = $pdo->prepare($sql);
                $result = $stmt->execute([
                    $dossier_id,
                    $chef_commission_id,
                    $chef_commission_role,
                    $cadre_dppg_id,
                    $cadre_daj_id
                ]);

                if ($result) {
                    // Un dossier en création passe « en cours » ; un dossier déjà payé (ou dont la
                    // note est transmise) garde son statut pour ne pas faire reculer le circuit.
                    $ancien_statut = $dossier['statut'];
                    $nouveau_statut = in_array($ancien_statut, ['brouillon', 'cree']) ? 'en_cours' : $ancien_statut;
                    if ($nouveau_statut !== $ancien_statut) {
                        $stmt = $pdo->prepare("UPDATE dossiers SET statut = ? WHERE id = ?");
                        $stmt->execute([$nouveau_statut, $dossier_id]);
                    }

                    addHistoriqueDossier($dossier_id, $_SESSION['user_id'], 'constitution_commission',
                        'Commission constituée' . ($deja_paye ? ' après paiement anticipé' : ''),
                        $ancien_statut, $nouveau_statut);

                    $pdo->commit();

                    // Sur un dossier déjà payé, les membres peuvent commencer tout de suite
                    if ($deja_paye) {
                        $msg = 'Vous êtes membre de la commission du dossier ' . $dossier['numero']
                             . ', déjà payé : l\'analyse juridique et l\'inspection peuvent commencer.';
                        foreach (['chef_commission', 'cadre_dppg', 'cadre_daj'] as $fonction) {
                            createNotification($dossier_id, $fonction, $msg, 'commission_constituee');
                        }
                    }

                    redirect(url('modules/dossiers/view.php?id=' . $dossier_id),
                            $deja_paye
                                ? 'Commission constituée. Le dossier étant déjà payé, les membres ont été prévenus.'
                                : 'Commission constituée avec succès. Le dossier passe en statut "En cours"', 'success');
                } else {
                    throw new Exception('Erreur lors de la création de la commission');
                }

            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollback();
                }
                $errors[] = 'Erreur lors de la constitution de la commission: ' . $e->getMessage();
            }
        }
    }
}

$page_title = 'Constitution de commission - Dossier ' . $dossier['numero'];
require_once '../../includes/ui.php';
require_once '../../includes/header.php';
?>

<?php echo uiEnteteDossier($dossier, 'Constitution de la commission'); ?>

<div class="row">
    <div class="col-xl-9">
        <div class="card">
            <div class="card-header">
                <h2 class="card-title-sm"><i class="fas fa-users me-1" aria-hidden="true"></i> Constitution de la commission</h2>
                <span class="text-muted-sgdi small">Trois membres obligatoires : cadre DPPG, cadre DAJ et chef de commission</span>
            </div>

            <div class="card-body">
                <?php if (!empty($errors)): ?>
                <div class="alert alert-danger">
                    <ul class="mb-0">
                        <?php foreach ($errors as $error): ?>
                        <li><?php echo sanitize($error); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <div class="alert alert-info">
                    <h6><i class="fas fa-info-circle"></i> Constitution obligatoire</h6>
                    <p class="mb-0">
                        La commission doit comprendre <strong>3 membres obligatoires</strong>:
                    </p>
                    <ul class="mb-0 mt-2">
                        <li>Un Chef de commission (Chef de Commission, Chef de Service OU Sous-Directeur) - <strong>Président</strong></li>
                        <li>Un Cadre DPPG - <strong>Inspecteur technique</strong></li>
                        <li>Un Cadre DAJ - <strong>Analyse juridique et réglementaire</strong></li>
                    </ul>
                </div>

                <form method="POST" id="commission-form">
                    <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">

                    <!-- Chef de commission -->
                    <div class="mb-4">
                        <h6 class="text-primary">
                            <i class="fas fa-user-tie"></i> Chef de la commission
                        </h6>

                        <!-- Sélection du chef de commission -->
                        <div class="mb-3">
                            <label for="chef_commission_id" class="form-label">Sélectionner le chef de commission *</label>
                            <small class="form-text text-muted">Le Chef de Service SDTD désigne qui sera le chef de cette commission d'inspection</small>

                            <?php if (empty($chefs_directeurs)): ?>
                            <div class="alert alert-warning">
                                <i class="fas fa-exclamation-triangle"></i>
                                Aucun chef/directeur disponible. Veuillez contacter l'administrateur.
                            </div>
                            <?php else: ?>
                            <select class="form-select" id="chef_commission_id" name="chef_commission_id" required onchange="updateChefRole()">
                                <option value="">Choisir un chef de commission</option>
                                <?php foreach ($chefs_directeurs as $chef):
                                    // Déterminer le libellé du rôle
                                    $role_label = 'Chef de Commission';
                                    if ($chef['role'] === 'chef_service') {
                                        $role_label = 'Chef Service SDTD';
                                    } elseif ($chef['role'] === 'sous_directeur') {
                                        $role_label = 'Sous-Directeur SDTD';
                                    } elseif ($chef['role'] === 'billeteur') {
                                        $role_label = 'Billeteur DPPG';
                                    }
                                ?>
                                <option value="<?php echo $chef['id']; ?>" data-role="<?php echo $chef['role']; ?>"
                                        <?php echo (intval($_POST['chef_commission_id'] ?? 0) === intval($chef['id'])) ? 'selected' : ''; ?>>
                                    <?php echo sanitize($chef['prenom'] . ' ' . $chef['nom']); ?>
                                    (<?php echo $role_label; ?>)
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <input type="hidden" name="chef_commission_role" id="chef_commission_role" value="<?php echo sanitize($_POST['chef_commission_role'] ?? ''); ?>">
                            <div class="mt-2">
                                <small id="role-indicator" class="form-text"></small>
                                <div class="alert alert-info mt-2" style="font-size: 0.875rem;">
                                    <strong>🔍 Debug:</strong> Valeur du champ chef_commission_role = '<span id="debug-role-value" style="font-weight: bold; color: red;">vide</span>'
                                </div>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Cadre DPPG -->
                    <div class="mb-4">
                        <h6 class="text-primary">
                            <i class="fas fa-user-hard-hat"></i> Inspecteur technique (Cadre DPPG)
                        </h6>
                        <div class="mb-3">
                            <label for="cadre_dppg_id" class="form-label">Sélectionner le cadre DPPG *</label>
                            <?php if (empty($cadres_dppg)): ?>
                            <div class="alert alert-warning">
                                <i class="fas fa-exclamation-triangle"></i>
                                Aucun cadre DPPG disponible. Veuillez contacter l'administrateur.
                            </div>
                            <?php else: ?>
                            <select class="form-select" id="cadre_dppg_id" name="cadre_dppg_id" required>
                                <option value="">Choisir un cadre DPPG</option>
                                <?php foreach ($cadres_dppg as $cadre): ?>
                                <option value="<?php echo $cadre['id']; ?>"
                                        <?php echo (intval($_POST['cadre_dppg_id'] ?? 0) === intval($cadre['id'])) ? 'selected' : ''; ?>>
                                    <?php echo sanitize($cadre['prenom'] . ' ' . $cadre['nom']); ?>
                                    <?php if ($cadre['email']): ?>
                                    - <?php echo sanitize($cadre['email']); ?>
                                    <?php endif; ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Cadre DAJ -->
                    <div class="mb-4">
                        <h6 class="text-primary">
                            <i class="fas fa-balance-scale"></i> Cadre DAJ (Analyse juridique)
                        </h6>
                        <div class="mb-3">
                            <label for="cadre_daj_id" class="form-label">Sélectionner le cadre DAJ *</label>
                            <?php if (empty($cadres_daj)): ?>
                            <div class="alert alert-warning">
                                <i class="fas fa-exclamation-triangle"></i>
                                Aucun cadre DAJ disponible. Veuillez contacter l'administrateur.
                            </div>
                            <?php else: ?>
                            <select class="form-select" id="cadre_daj_id" name="cadre_daj_id" required>
                                <option value="">Choisir un cadre DAJ</option>
                                <?php foreach ($cadres_daj as $cadre): ?>
                                <option value="<?php echo $cadre['id']; ?>"
                                        <?php echo (intval($_POST['cadre_daj_id'] ?? 0) === intval($cadre['id'])) ? 'selected' : ''; ?>>
                                    <?php echo sanitize($cadre['prenom'] . ' ' . $cadre['nom']); ?>
                                    <?php if ($cadre['email']): ?>
                                    - <?php echo sanitize($cadre['email']); ?>
                                    <?php endif; ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="alert alert-success">
                        <h6><i class="fas fa-forward"></i> Après constitution</h6>
                        <p class="mb-0">
                            Une fois la commission constituée, le dossier passera automatiquement au statut
                            <strong>"En cours"</strong> et une note de frais sera générée pour le paiement
                            des frais d'inspection.
                        </p>
                    </div>

                    <div class="d-flex justify-content-between mt-4">
                        <a href="<?php echo url('modules/dossiers/view.php?id=' . $dossier_id); ?>" class="btn btn-secondary">
                            <i class="fas fa-arrow-left"></i> Retour
                        </a>
                        <?php if (!empty($cadres_dppg) && !empty($cadres_daj) && ($_SESSION['user_role'] === 'chef_service' || !empty($chefs_directeurs))): ?>
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-users"></i> Constituer la commission
                        </button>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
function updateChefRole() {
    const select = document.getElementById('chef_commission_id');
    const roleInput = document.getElementById('chef_commission_role');

    if (select.value) {
        const selectedOption = select.options[select.selectedIndex];
        const role = selectedOption.getAttribute('data-role');

        // Garder le rôle exact de l'utilisateur sélectionné
        roleInput.value = role;

        // Afficher un indicateur visuel
        const indicator = document.getElementById('role-indicator');
        if (indicator) {
            indicator.textContent = ' ✓ Rôle: ' + role;
            indicator.style.color = 'green';
        }

        // Mettre à jour l'affichage debug
        const debugDisplay = document.getElementById('debug-role-value');
        if (debugDisplay) {
            debugDisplay.textContent = role;
            debugDisplay.style.color = 'green';
        }
    } else {
        roleInput.value = '';

        const indicator = document.getElementById('role-indicator');
        if (indicator) {
            indicator.textContent = '';
        }

        const debugDisplay = document.getElementById('debug-role-value');
        if (debugDisplay) {
            debugDisplay.textContent = 'vide';
            debugDisplay.style.color = 'red';
        }
    }
}

// FORCER la mise à jour du rôle au chargement si une valeur est pré-sélectionnée
document.addEventListener('DOMContentLoaded', function() {
    const selectElement = document.getElementById('chef_commission_id');
    if (selectElement && selectElement.value) {
        updateChefRole();
    }

    const form = document.getElementById('commission-form');
    if (form) {
        form.addEventListener('submit', function(e) {
            const roleInput = document.getElementById('chef_commission_role');
            const selectInput = document.getElementById('chef_commission_id');

            if (selectInput.value && !roleInput.value) {
                e.preventDefault();
                alert('ERREUR: Le rôle du chef de commission n\'a pas été détecté.\n\nVeuillez:\n1. Recharger la page (F5)\n2. Resélectionner le chef de commission\n3. Réessayer');
                return false;
            }

            if (!roleInput.value) {
                e.preventDefault();
                alert('Veuillez sélectionner un chef de commission');
                return false;
            }

            const validRoles = ['chef_service', 'chef_commission', 'sous_directeur', 'directeur', 'billeteur'];
            if (!validRoles.includes(roleInput.value)) {
                e.preventDefault();
                alert('ERREUR: Rôle invalide "' + roleInput.value + '".\n\nRôles acceptés: ' + validRoles.join(', '));
                return false;
            }
        });
    }
});
</script>

<?php require_once '../../includes/footer.php'; ?>