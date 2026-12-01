<?php
// Ancienne page conservée pour les liens existants (e-mails, favoris).
// Le visa du Sous-Directeur se fait désormais sur une page unique, branchée sur le moteur du circuit.
require_once '../../includes/auth.php';
requireLogin();
$id = (int) ($_GET['id'] ?? 0);
redirect(url($id ? 'modules/sous_directeur/viser.php?id=' . $id : 'modules/sous_directeur/liste_a_viser.php'));
