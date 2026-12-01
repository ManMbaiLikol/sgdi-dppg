<?php
/**
 * SGDI - Avis sur un dossier
 *
 * Les intervenants (inspecteur, DAJ, chef de commission, Chef de Service,
 * Sous-Directeur) peuvent adresser un avis écrit sur un dossier aux
 * destinataires de leur choix, en priorité ceux qui instruisent le dossier
 * (inspecteur et cadre DAJ de la commission).
 *
 * Un avis n'est visible que de son auteur et de ses destinataires.
 * Chaque destinataire reçoit une notification (in-app et e-mail si activé).
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/functions.php';

/** Rôles de compte autorisés à rédiger un avis. */
const AVIS_ROLES_AUTEURS = ['cadre_dppg', 'cadre_daj', 'chef_commission', 'chef_service', 'sous_directeur'];

/** Crée les tables au premier usage (aucune commande à lancer en production). */
function avisInstallerTables() {
    global $pdo;
    static $fait = false;
    if ($fait) {
        return;
    }
    // Un CREATE TABLE, même « IF NOT EXISTS », valide implicitement toute transaction
    // en cours : on ne le lance que si une table manque réellement.
    $existantes = $pdo->query("SHOW TABLES LIKE 'avis\\_%'")->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('avis_dossier', $existantes, true) && in_array('avis_destinataires', $existantes, true)) {
        // Mise à niveau : colonne parent_id (réponses rattachées à l'avis d'origine)
        if (!$pdo->query("SHOW COLUMNS FROM avis_dossier LIKE 'parent_id'")->fetchColumn()) {
            if ($pdo->inTransaction()) {
                throw new RuntimeException('Table des avis à mettre à niveau : impossible pendant une transaction.');
            }
            $pdo->exec("ALTER TABLE avis_dossier ADD COLUMN parent_id INT NULL AFTER dossier_id, ADD INDEX idx_avis_parent (parent_id)");
        }
        $fait = true;
        return;
    }
    if ($pdo->inTransaction()) {
        throw new RuntimeException('Tables des avis absentes : création impossible pendant une transaction.');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS avis_dossier (
        id INT AUTO_INCREMENT PRIMARY KEY,
        dossier_id INT NOT NULL,
        parent_id INT NULL,
        auteur_id INT NOT NULL,
        message TEXT NOT NULL,
        date_creation DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_avis_dossier (dossier_id, date_creation),
        INDEX idx_avis_parent (parent_id),
        CONSTRAINT fk_avis_dossier FOREIGN KEY (dossier_id) REFERENCES dossiers(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS avis_destinataires (
        avis_id INT NOT NULL,
        user_id INT NOT NULL,
        lu_le DATETIME NULL,
        PRIMARY KEY (avis_id, user_id),
        INDEX idx_avis_dest_user (user_id, lu_le),
        CONSTRAINT fk_avis_dest_avis FOREIGN KEY (avis_id) REFERENCES avis_dossier(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $fait = true;
}

/** Membres de la commission du dossier (ou null). */
function avisCommission($dossier_id) {
    global $pdo;
    $stmt = $pdo->prepare('SELECT chef_commission_id, cadre_dppg_id, cadre_daj_id FROM commissions WHERE dossier_id = ?');
    $stmt->execute([$dossier_id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * L'utilisateur peut-il rédiger un avis sur ce dossier ?
 * Chef de Service et Sous-Directeur : sur tout dossier.
 * Inspecteur, DAJ, chef de commission : sur les dossiers de leur commission
 * (le chef de commission est reconnu quel que soit son rôle de compte).
 */
function avisPeutEcrire($dossier_id, $user_id, $role) {
    if (in_array($role, ['chef_service', 'sous_directeur'], true)) {
        return true;
    }
    $c = avisCommission($dossier_id);
    if (!$c) {
        return false;
    }
    return in_array((int) $user_id, array_map('intval', $c), true)
        && (in_array($role, AVIS_ROLES_AUTEURS, true) || (int) $c['chef_commission_id'] === (int) $user_id);
}

/** Libellé d'un rôle de compte, pour la liste des destinataires. */
function avisLibelleRole($role) {
    $libelles = [
        'chef_service' => 'Chef de Service', 'sous_directeur' => 'Sous-Directeur', 'directeur' => 'Directeur',
        'cabinet' => 'Cabinet du Ministre', 'cadre_dppg' => 'Cadre DPPG', 'cadre_daj' => 'Cadre DAJ',
        'chef_commission' => 'Chef de commission', 'billeteur' => 'Billeteur',
    ];
    return $libelles[$role] ?? $role;
}

/**
 * Destinataires possibles : les utilisateurs actifs qui ont accès au dossier,
 * selon la règle d'accès de la fiche dossier (canAccessDossier). Leur fonction dans
 * la commission du dossier est indiquée en priorité. L'administrateur n'est pas proposé.
 *
 * @return array user_id => ['nom' => ..., 'fonction' => ...], membres de la commission d'abord
 */
function avisDestinatairesPossibles($dossier_id, $auteur_id) {
    global $pdo;
    if (!function_exists('canAccessDossier')) {
        require_once __DIR__ . '/../modules/dossiers/functions.php';
    }

    $fonctions_commission = [];
    if ($c = avisCommission($dossier_id)) {
        $fonctions_commission[(int) $c['cadre_dppg_id']][] = 'Inspecteur (cadre DPPG)';
        $fonctions_commission[(int) $c['cadre_daj_id']][] = 'Cadre DAJ';
        $fonctions_commission[(int) $c['chef_commission_id']][] = 'Chef de commission';
    }

    $stmt = $pdo->prepare("SELECT id, nom, prenom, role FROM users
                           WHERE actif = 1 AND id <> ? AND role NOT IN ('admin', 'lecteur_public')
                           ORDER BY nom, prenom");
    $stmt->execute([(int) $auteur_id]);

    $commission = [];
    $autres = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $id = (int) $u['id'];
        if (!canAccessDossier($dossier_id, $id, $u['role'])) {
            continue;
        }
        $entree = ['nom' => trim($u['prenom'] . ' ' . $u['nom'])];
        if (isset($fonctions_commission[$id])) {
            $entree['fonction'] = implode(' · ', $fonctions_commission[$id]);
            $commission[$id] = $entree;
        } else {
            $entree['fonction'] = avisLibelleRole($u['role']);
            $autres[$id] = $entree;
        }
    }
    return $commission + $autres;
}

/**
 * Enregistre un avis et prévient ses destinataires.
 * @return array ['ok' => bool, 'message' => string]
 */
function avisEnvoyer($dossier_id, $auteur_id, $role, $message, array $destinataires, $parent_id = null) {
    global $pdo;
    try {
        avisInstallerTables();
    } catch (Exception $e) {
        error_log('Avis : ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Erreur technique : l\'avis n\'a pas été enregistré.'];
    }

    $message = trim((string) $message);
    if (!avisPeutEcrire($dossier_id, $auteur_id, $role)) {
        return ['ok' => false, 'message' => 'Vous ne pouvez pas donner d\'avis sur ce dossier.'];
    }
    if ($message === '') {
        return ['ok' => false, 'message' => 'L\'avis est vide.'];
    }
    if (mb_strlen($message) > 5000) {
        return ['ok' => false, 'message' => 'L\'avis dépasse 5 000 caractères.'];
    }

    // Seuls les destinataires proposés sont acceptés (pas d'envoi à un utilisateur arbitraire)
    $possibles = avisDestinatairesPossibles($dossier_id, $auteur_id);
    $ids = array_values(array_unique(array_filter(array_map('intval', $destinataires), function ($id) use ($possibles) {
        return isset($possibles[$id]);
    })));
    if (!$ids) {
        return ['ok' => false, 'message' => 'Choisissez au moins un destinataire.'];
    }

    // Réponse : l'avis d'origine doit être sur ce dossier et visible de l'auteur de la réponse.
    // Les réponses sont toujours rattachées à l'avis racine (fil à un seul niveau).
    if ($parent_id) {
        $stmt = $pdo->prepare('SELECT a.id, a.parent_id FROM avis_dossier a
                               WHERE a.id = ? AND a.dossier_id = ?
                                 AND (a.auteur_id = ? OR EXISTS (SELECT 1 FROM avis_destinataires ad WHERE ad.avis_id = a.id AND ad.user_id = ?))');
        $stmt->execute([(int) $parent_id, $dossier_id, $auteur_id, $auteur_id]);
        $parent = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$parent) {
            return ['ok' => false, 'message' => 'L\'avis auquel vous répondez est introuvable.'];
        }
        $parent_id = (int) ($parent['parent_id'] ?: $parent['id']);
    } else {
        $parent_id = null;
    }

    // Réutilise la transaction de l'appelant s'il en a ouvert une
    $transaction_locale = !$pdo->inTransaction();
    try {
        if ($transaction_locale) {
            $pdo->beginTransaction();
        }
        $pdo->prepare('INSERT INTO avis_dossier (dossier_id, parent_id, auteur_id, message) VALUES (?, ?, ?, ?)')
            ->execute([$dossier_id, $parent_id, $auteur_id, $message]);
        $avis_id = (int) $pdo->lastInsertId();
        $stmt = $pdo->prepare('INSERT INTO avis_destinataires (avis_id, user_id) VALUES (?, ?)');
        foreach ($ids as $uid) {
            $stmt->execute([$avis_id, $uid]);
        }
        // Répondre vaut lecture du fil
        if ($parent_id) {
            $pdo->prepare('UPDATE avis_destinataires ad JOIN avis_dossier a ON a.id = ad.avis_id
                           SET ad.lu_le = NOW() WHERE (a.id = ? OR a.parent_id = ?) AND ad.user_id = ? AND ad.lu_le IS NULL')
                ->execute([$parent_id, $parent_id, $auteur_id]);
        }
        $noms = implode(', ', array_map(function ($id) use ($possibles) { return $possibles[$id]['nom']; }, $ids));
        addHistoriqueDossier($dossier_id, $auteur_id, 'avis_emis', ($parent_id ? 'Réponse à un avis, adressée à : ' : 'Avis adressé à : ') . $noms);
        if ($transaction_locale) {
            $pdo->commit();
        }
    } catch (Exception $e) {
        if ($transaction_locale && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Avis non enregistré : ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Erreur technique : l\'avis n\'a pas été enregistré.'];
    }

    avisNotifier($dossier_id, $auteur_id, $message, $ids, (bool) $parent_id);
    return ['ok' => true, 'message' => ($parent_id ? 'Réponse envoyée à ' : 'Avis envoyé à ') . $noms . '.'];
}

function avisNotifier($dossier_id, $auteur_id, $message, array $ids, $est_reponse = false) {
    global $pdo;
    try {
        $stmt = $pdo->prepare('SELECT d.numero, u.prenom, u.nom FROM dossiers d, users u WHERE d.id = ? AND u.id = ?');
        $stmt->execute([$dossier_id, $auteur_id]);
        $info = $stmt->fetch(PDO::FETCH_ASSOC);
        $auteur = trim($info['prenom'] . ' ' . $info['nom']);
        $titre = ($est_reponse ? 'Réponse de ' : 'Avis de ') . $auteur . ' — ' . $info['numero'];
        $extrait = mb_strlen($message) > 300 ? mb_substr($message, 0, 300) . '…' : $message;

        $notif = $pdo->prepare("INSERT INTO notifications (user_id, type, titre, message, dossier_id, lue, date_creation)
                                VALUES (?, 'avis_dossier', ?, ?, ?, 0, NOW())");
        foreach ($ids as $uid) {
            $notif->execute([$uid, $titre, $extrait, $dossier_id]);
        }

        if (!function_exists('sendEmail')) {
            require_once __DIR__ . '/email.php';
        }
        $place = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT email FROM users WHERE id IN ($place) AND email IS NOT NULL AND email <> ''");
        $stmt->execute($ids);
        $lien = url('modules/dossiers/view.php?id=' . (int) $dossier_id . '#avis');
        $corps = '<p><strong>' . htmlspecialchars($auteur) . '</strong> vous adresse un avis sur le dossier <strong>'
               . htmlspecialchars($info['numero']) . '</strong> :</p><blockquote>' . nl2br(htmlspecialchars($extrait))
               . '</blockquote><p><a href="' . htmlspecialchars($lien) . '">Ouvrir le dossier</a></p>';
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $email) {
            sendEmail($email, 'SGDI - ' . $titre, $corps);
        }
    } catch (Exception $e) {
        error_log('Avis - notification non envoyée : ' . $e->getMessage());
    }
}


/**
 * Avis visibles par l'utilisateur sur un dossier (écrits par lui ou qui lui sont adressés),
 * du plus ancien au plus récent. Les avis reçus sont marqués lus si $marquer_lus.
 */
function avisDuDossier($dossier_id, $user_id, $marquer_lus = true) {
    global $pdo;
    avisInstallerTables();
    $stmt = $pdo->prepare("
        SELECT a.id, a.parent_id, a.dossier_id, a.message, a.date_creation, a.auteur_id,
               ua.prenom AS auteur_prenom, ua.nom AS auteur_nom, ua.role AS auteur_role,
               GROUP_CONCAT(CONCAT(ud.prenom, ' ', ud.nom) ORDER BY ud.nom SEPARATOR ', ') AS destinataires,
               GROUP_CONCAT(ud.id) AS destinataires_ids,
               MAX(CASE WHEN ad.user_id = ? THEN 1 ELSE 0 END) AS recu,
               MAX(CASE WHEN ad.user_id = ? AND ad.lu_le IS NULL THEN 1 ELSE 0 END) AS non_lu
        FROM avis_dossier a
        JOIN users ua ON ua.id = a.auteur_id
        JOIN avis_destinataires ad ON ad.avis_id = a.id
        JOIN users ud ON ud.id = ad.user_id
        WHERE a.dossier_id = ?
        GROUP BY a.id
        HAVING a.auteur_id = ? OR recu = 1
        ORDER BY a.date_creation ASC, a.id ASC");
    $stmt->execute([$user_id, $user_id, $dossier_id, $user_id]);
    $avis = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if ($marquer_lus) {
        $pdo->prepare('UPDATE avis_destinataires ad JOIN avis_dossier a ON a.id = ad.avis_id
                       SET ad.lu_le = NOW() WHERE a.dossier_id = ? AND ad.user_id = ? AND ad.lu_le IS NULL')
            ->execute([$dossier_id, $user_id]);
    }
    return $avis;
}

/**
 * Regroupe les avis en fils : chaque avis d'origine suivi de ses réponses.
 * Une réponse dont l'avis d'origine n'est pas visible par l'utilisateur ouvre son propre fil.
 * @return array liste de ['racine' => avis, 'reponses' => [avis…]], fils les plus anciens d'abord
 */
function avisEnFils(array $avis) {
    $visibles = [];
    foreach ($avis as $a) {
        $visibles[(int) $a['id']] = true;
    }
    $fils = [];
    foreach ($avis as $a) {
        $parent = (int) $a['parent_id'];
        if ($parent && isset($visibles[$parent])) {
            $fils[$parent]['reponses'][] = $a;
        } else {
            $fils[(int) $a['id']]['racine'] = $a;
        }
    }
    $resultat = [];
    foreach ($fils as $f) {
        if (isset($f['racine'])) {
            $resultat[] = ['racine' => $f['racine'], 'reponses' => $f['reponses'] ?? []];
        }
    }
    return $resultat;
}

/** Nombre d'avis reçus non lus (tous dossiers). */
function avisNonLus($user_id) {
    global $pdo;
    try {
        avisInstallerTables();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM avis_destinataires WHERE user_id = ? AND lu_le IS NULL');
        $stmt->execute([$user_id]);
        return (int) $stmt->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

function avisH($s) {
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

/**
 * Bouton « Répondre » et son formulaire replié, sous un avis reçu.
 * La réponse va à l'auteur de l'avis ; « répondre à tous » y ajoute les autres destinataires.
 *
 * @param array  $a      Avis (id, dossier_id, auteur_id, auteur_prenom, auteur_nom, destinataires_ids)
 * @param string $retour Page où revenir après l'envoi
 */
function avisFormulaireReponse(array $a, $retour) {
    $user_id = (int) $_SESSION['user_id'];
    $fid = 'avis-rep-' . (int) $a['id'];
    $autres = array_values(array_diff(
        array_map('intval', explode(',', (string) $a['destinataires_ids'])),
        [$user_id, (int) $a['auteur_id']]
    ));

    $html = '<button type="button" class="btn btn-link btn-sm p-0 mt-1" aria-expanded="false" aria-controls="' . $fid . '" '
          . 'onclick="var f=document.getElementById(\'' . $fid . '\');f.hidden=!f.hidden;'
          . 'this.setAttribute(\'aria-expanded\',!f.hidden);if(!f.hidden)f.querySelector(\'textarea\').focus();">'
          . '<i class="fas fa-reply me-1" aria-hidden="true"></i>Répondre</button>'
          . '<form method="post" action="' . avisH(url('modules/dossiers/avis.php')) . '" id="' . $fid . '" class="mt-2 fw-normal" hidden>'
          . '<input type="hidden" name="csrf_token" value="' . avisH(generateCSRFToken()) . '">'
          . '<input type="hidden" name="dossier_id" value="' . (int) $a['dossier_id'] . '">'
          . '<input type="hidden" name="parent_id" value="' . (int) $a['id'] . '">'
          . '<input type="hidden" name="retour" value="' . avisH($retour) . '">'
          . '<input type="hidden" name="destinataires[]" value="' . (int) $a['auteur_id'] . '">'
          . '<label class="form-label small mb-1" for="' . $fid . '-msg">Réponse à '
          . avisH($a['auteur_prenom'] . ' ' . $a['auteur_nom']) . '</label>'
          . '<textarea class="form-control form-control-sm mb-2" id="' . $fid . '-msg" name="message" rows="2" maxlength="5000" required></textarea>';
    if ($autres) {
        $html .= '<div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="' . $fid . '-tous" '
               . 'name="destinataires_tous" value="' . avisH(implode(',', $autres)) . '">'
               . '<label class="form-check-label small" for="' . $fid . '-tous">Répondre à tous les destinataires</label></div>';
    }
    return $html . '<button type="submit" class="btn btn-primary btn-sm">'
         . '<i class="fas fa-paper-plane me-1" aria-hidden="true"></i>Envoyer</button> '
         . '<button type="button" class="btn btn-outline-secondary btn-sm" onclick="this.form.hidden=true">Annuler</button></form>';
}

/** Un avis dans le fil : en-tête (auteur → destinataires · date), texte, bouton Répondre. */
function avisRenduMessage(array $a, $peut_repondre, $retour, $est_reponse) {
    $user_id = (int) $_SESSION['user_id'];
    $de_moi = (int) $a['auteur_id'] === $user_id;
    $classes = trim(($est_reponse ? 'ms-3 ps-2 border-start border-2 mt-2' : '') . ($a['non_lu'] ? ' fw-semibold' : ''));
    $html = '<div class="' . $classes . '">'
          . '<div class="small text-muted">'
          . ($est_reponse ? '<i class="fas fa-reply me-1" aria-hidden="true"></i>' : '')
          . ($de_moi ? 'Vous' : avisH($a['auteur_prenom'] . ' ' . $a['auteur_nom']))
          . ' → ' . avisH($a['destinataires']) . ' · ' . avisH(date('d/m/Y H:i', strtotime($a['date_creation'])))
          . ($a['non_lu'] ? ' <span class="badge bg-primary">Nouveau</span>' : '') . '</div>'
          . '<div class="mt-1" style="white-space:pre-wrap">' . avisH($a['message']) . '</div>';
    if (!$de_moi && $peut_repondre) {
        $html .= avisFormulaireReponse($a, $retour);
    }
    return $html . '</div>';
}

/**
 * Menu déroulant à choix multiple des destinataires (personnes ayant accès au dossier).
 * Le bouton résume la sélection ; l'envoi est bloqué tant qu'aucun destinataire n'est choisi.
 */
function avisMenuDestinataires($form_id, array $possibles) {
    $menu_id = $form_id . '-dest';
    if (!$possibles) {
        return '<p class="small text-muted">Aucune autre personne n\'a accès à ce dossier pour l\'instant.</p>';
    }

    // Résumé du bouton et validation : aucun envoi sans destinataire
    $js = "(function(m){var c=m.querySelectorAll('input[type=checkbox]:checked'),b=m.querySelector('.avis-dest-resume'),"
        . "n=Array.prototype.map.call(c,function(x){return x.dataset.nom;});"
        . "b.textContent=n.length?(n.length<=2?n.join(', '):n.slice(0,2).join(', ')+' +'+(n.length-2)):'Choisir les destinataires…';"
        . "m.querySelector('.avis-dest-requis').setCustomValidity(n.length?'':'Choisissez au moins un destinataire.');"
        . "})(document.getElementById('" . $menu_id . "'))";

    $html = '<label class="small fw-semibold mb-1 d-block" id="' . $menu_id . '-label">Destinataires</label>'
          . '<div class="dropdown" id="' . $menu_id . '">'
          . '<input type="text" class="avis-dest-requis visually-hidden" tabindex="-1" aria-hidden="true">'
          . '<button type="button" class="form-select form-select-sm text-start text-truncate" data-bs-toggle="dropdown" '
          . 'data-bs-auto-close="outside" aria-expanded="false" aria-labelledby="' . $menu_id . '-label">'
          . '<span class="avis-dest-resume">Choisir les destinataires…</span></button>'
          . '<div class="dropdown-menu w-100 p-2 shadow-sm" style="max-height:280px;overflow-y:auto">';
    foreach ($possibles as $id => $p) {
        $cid = $form_id . '-d' . (int) $id;
        $html .= '<div class="form-check py-1"><input class="form-check-input" type="checkbox" name="destinataires[]" value="' . (int) $id
               . '" id="' . $cid . '" data-nom="' . avisH($p['nom']) . '" onchange="' . avisH($js) . '">'
               . '<label class="form-check-label small w-100" for="' . $cid . '">' . avisH($p['nom'])
               . '<span class="d-block text-muted">' . avisH($p['fonction']) . '</span></label></div>';
    }
    // Appliquer le résumé et la contrainte dès l'affichage
    return $html . '</div></div><script>' . $js . '</script>';
}

/**
 * Bloc « Avis sur le dossier » : fils de discussion (avis d'origine puis ses réponses),
 * suivis du formulaire pour un nouvel avis. À placer hors de tout autre <form>.
 */
function avisBloc($dossier_id, $titre = 'Avis sur le dossier') {
    $user_id = (int) $_SESSION['user_id'];
    $peut_ecrire = avisPeutEcrire($dossier_id, $user_id, $_SESSION['user_role']);
    $avis = avisDuDossier($dossier_id, $user_id);

    if (!$peut_ecrire && !$avis) {
        return '';
    }

    $retour = $_SERVER['REQUEST_URI'] ?? '';
    $form_id = 'avis-form-' . (int) $dossier_id;

    $html = '<div class="card mb-4" id="avis"><div class="card-header d-flex justify-content-between align-items-center">'
          . '<h6 class="card-title mb-0"><i class="fas fa-comments me-1" aria-hidden="true"></i> ' . avisH($titre) . '</h6>'
          . '<span class="badge bg-secondary">' . count($avis) . '</span></div><div class="card-body">';

    // 1. Les échanges, dans l'ordre où ils ont eu lieu : avis d'origine, puis ses réponses
    if (!$avis) {
        $html .= '<p class="small text-muted">Aucun avis échangé sur ce dossier.</p>';
    } else {
        $html .= '<ul class="list-unstyled mb-3">';
        foreach (avisEnFils($avis) as $i => $f) {
            $html .= '<li class="' . ($i ? 'border-top pt-2 mt-2' : '') . '">'
                   . avisRenduMessage($f['racine'], $peut_ecrire, $retour, false);
            foreach ($f['reponses'] as $r) {
                $html .= avisRenduMessage($r, $peut_ecrire, $retour, true);
            }
            $html .= '</li>';
        }
        $html .= '</ul>';
    }

    // 2. Nouvel avis
    if ($peut_ecrire) {
        $possibles = avisDestinatairesPossibles($dossier_id, $user_id);
        $html .= '<form method="post" action="' . avisH(url('modules/dossiers/avis.php')) . '" id="' . $form_id . '"'
               . ($avis ? ' class="border-top pt-3"' : '') . '>'
               . '<input type="hidden" name="csrf_token" value="' . avisH(generateCSRFToken()) . '">'
               . '<input type="hidden" name="dossier_id" value="' . (int) $dossier_id . '">'
               . '<input type="hidden" name="retour" value="' . avisH($retour) . '">'
               . '<label class="form-label small fw-semibold" for="' . $form_id . '-msg">Nouvel avis</label>'
               . '<textarea class="form-control mb-2" id="' . $form_id . '-msg" name="message" rows="3" maxlength="5000" required '
               . 'placeholder="Observations, points à vérifier sur le terrain, pièces à contrôler…"></textarea>'
               . avisMenuDestinataires($form_id, $possibles)
               . '<button type="submit" class="btn btn-primary btn-sm mt-2"' . ($possibles ? '' : ' disabled') . '>'
               . '<i class="fas fa-paper-plane me-1" aria-hidden="true"></i> Envoyer l\'avis</button></form>';
    }
    return $html . '</div></div>';
}
