<?php
// Ancienne liste conservée pour les liens existants : les décisions à prendre sont sur le tableau de bord du Cabinet.
require_once '../../includes/auth.php';
requireLogin();
redirect(url('modules/ministre/dashboard.php'));
