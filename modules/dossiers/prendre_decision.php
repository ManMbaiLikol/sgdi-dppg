<?php
// Ancienne page conservée pour les liens existants (e-mails, favoris).
// La décision ministérielle se prend sur une page unique, branchée sur le moteur du circuit.
require_once '../../includes/auth.php';
requireLogin();
$id = (int) ($_GET['id'] ?? 0);
redirect(url($id ? 'modules/ministre/decider.php?id=' . $id : 'modules/ministre/dashboard.php'));
