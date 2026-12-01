<?php
// Ancienne page conservée pour les liens existants (e-mails, favoris).
// L'analyse juridique se fait sur une page unique (modules/daj/analyse.php), branchée sur le moteur du circuit.
require_once '../../includes/auth.php';
requireLogin();
$id = (int) ($_GET['id'] ?? 0);
redirect(url($id ? 'modules/daj/analyse.php?id=' . $id : 'modules/daj/list.php'));
