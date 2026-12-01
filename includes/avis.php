<?php
/**
 * SGDI - Avis sur un dossier
 *
 * Règles de communication (validées en décembre 2026) :
 *   1. Avis descendant : un supérieur écrit librement à ceux qui sont en dessous de lui
 *      parmi les personnes ayant accès au dossier.
 *   2. Entre pairs de la commission : l'inspecteur et le cadre DAJ du dossier s'écrivent librement.
 *   3. Remontée : on répond toujours à un avis reçu ; pour prendre l'initiative vers le haut,
 *      seul un « signalement » motivé au supérieur DIRECT sur ce dossier est possible
 *      (pas de saut de niveau). Le N+1 filtre et transmet plus haut s'il le juge utile.
 *
 * Hiérarchie sur un dossier (le niveau dépend aussi de la fonction tenue dans la commission) :
 *   Cabinet (6) > Directeur (5) > Sous-Directeur (4) > Chef de Service (3)
 *   > chef de la commission du dossier (2) > inspecteur et cadre DAJ du dossier (1).
 * Le Billeteur n'a pas de niveau, sauf s'il préside la commission du dossier.
 *
 * Un avis n'est visible que de son auteur et de ses destinataires.
 * Chaque destinataire reçoit une notification (in-app et e-mail si activé).
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/functions.php';

/** Niveau hiérarchique attaché au rôle de compte. */
const AVIS_NIVEAUX_ROLES = ['cabinet' => 6, 'directeur' => 5, 'sous_directeur' => 4, 'chef_service' => 3];

/** Rôle de compte qui occupe chaque niveau au-dessus du chef de commission. */
const AVIS_ROLE_DU_NIVEAU = [3 => 'chef_service', 4 => 'sous_directeur', 5 => 'directeur', 6 => 'cabinet'];

/** Motifs d'un signalement au supérieur. */
const AVIS_MOTIFS_SIGNALEMENT = [
    'anomalie_terrain' => 'Anomalie constatée sur le terrain',
    'piece' => 'Pièce douteuse ou manquante',
    'arbitrage' => 'Besoin d\'arbitrage',
    'autre' => 'Autre',
];

/** Crée ou met à niveau les tables au premier usage (aucune commande à lancer en production). */
function avisInstallerTables() {
    global $pdo;
    static $fait = false;
    if ($fait) {
        return;
    }
    // Un CREATE/ALTER TABLE valide implicitement toute transaction en cours :
    // on ne le lance que si c'est réellement nécessaire, et jamais pendant une transaction.
    $existantes = $pdo->query("SHOW TABLES LIKE 'avis\\_%'")->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('avis_dossier', $existantes, true) && in_array('avis_destinataires', $existantes, true)) {
        $colonnes = $pdo->query("SHOW COLUMNS FROM avis_dossier")->fetchAll(PDO::FETCH_COLUMN);
        $ajouts = [];
        if (!in_array('parent_id', $colonnes, true)) {
            $ajouts[] = "ADD COLUMN parent_id INT NULL AFTER dossier_id, ADD INDEX idx_avis_parent (parent_id)";
        }
        if (!in_array('nature', $colonnes, true)) {
            $ajouts[] = "ADD COLUMN nature ENUM('avis','signalement') NOT NULL DEFAULT 'avis' AFTER auteur_id";
        }
        if (!in_array('motif', $colonnes, true)) {
            $ajouts[] = "ADD COLUMN motif VARCHAR(30) NULL AFTER nature";
        }
        if ($ajouts) {
            if ($pdo->inTransaction()) {
                throw new RuntimeException('Table des avis à mettre à niveau : impossible pendant une transaction.');
            }
            $pdo->exec('ALTER TABLE avis_dossier ' . implode(', ', $ajouts));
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
        nature ENUM('avis','signalement') NOT NULL DEFAULT 'avis',
        motif VARCHAR(30) NULL,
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

/* -------------------------------------------------------------------------
 * Hiérarchie
 * ------------------------------------------------------------------------- */

/** Membres de la commission du dossier (ou null). */
function avisCommission($dossier_id) {
    global $pdo;
    $stmt = $pdo->prepare('SELECT chef_commission_id, cadre_dppg_id, cadre_daj_id FROM commissions WHERE dossier_id = ?');
    $stmt->execute([$dossier_id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Utilisateur actif (id, nom, prénom, rôle) ou null. */
function avisUtilisateur($user_id) {
    global $pdo;
    $stmt = $pdo->prepare('SELECT id, nom, prenom, role FROM users WHERE id = ? AND actif = 1');
    $stmt->execute([(int) $user_id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Niveau hiérarchique d'un utilisateur sur un dossier, ou null s'il est hors circuit.
 * On retient le plus élevé entre le rôle de compte et la fonction tenue dans la commission
 * (un Sous-Directeur qui préside la commission reste au niveau 4).
 */
function avisNiveau($dossier_id, $user_id, $role) {
    $niveau = AVIS_NIVEAUX_ROLES[$role] ?? null;
    $c = avisCommission($dossier_id);
    if ($c) {
        if ((int) $c['chef_commission_id'] === (int) $user_id) {
            $niveau = max($niveau ?? 0, 2);
        } elseif (in_array((int) $user_id, [(int) $c['cadre_dppg_id'], (int) $c['cadre_daj_id']], true)) {
            $niveau = max($niveau ?? 0, 1);
        }
    }
    return $niveau;
}

/** Les deux utilisateurs sont-ils l'inspecteur et le cadre DAJ de la commission du dossier ? */
function avisSontPairs($dossier_id, $a, $b) {
    $c = avisCommission($dossier_id);
    if (!$c || (int) $a === (int) $b) {
        return false;
    }
    $cadres = [(int) $c['cadre_dppg_id'], (int) $c['cadre_daj_id']];
    return in_array((int) $a, $cadres, true) && in_array((int) $b, $cadres, true);
}

/** Fonction affichée à côté du nom : fonction dans la commission, sinon rôle de compte. */
function avisFonction($dossier_id, $user_id, $role) {
    $c = avisCommission($dossier_id);
    $f = [];
    if ($c) {
        if ((int) $c['cadre_dppg_id'] === (int) $user_id) $f[] = 'Inspecteur (cadre DPPG)';
        if ((int) $c['cadre_daj_id'] === (int) $user_id) $f[] = 'Cadre DAJ';
        if ((int) $c['chef_commission_id'] === (int) $user_id) $f[] = 'Chef de commission';
    }
    if ($f) {
        return implode(' · ', $f);
    }
    $libelles = [
        'chef_service' => 'Chef de Service', 'sous_directeur' => 'Sous-Directeur', 'directeur' => 'Directeur',
        'cabinet' => 'Cabinet du Ministre', 'cadre_dppg' => 'Cadre DPPG', 'cadre_daj' => 'Cadre DAJ',
        'chef_commission' => 'Chef de commission', 'billeteur' => 'Billeteur',
    ];
    return $libelles[$role] ?? $role;
}

/**
 * Destinataires d'un NOUVEL avis : personnes ayant accès au dossier (règle de la fiche dossier)
 * qui sont en dessous de l'auteur, plus son pair de commission.
 *
 * @return array user_id => ['nom' => ..., 'fonction' => ...], membres de la commission d'abord
 */
function avisDestinatairesPossibles($dossier_id, $auteur_id) {
    global $pdo;
    if (!function_exists('canAccessDossier')) {
        require_once __DIR__ . '/../modules/dossiers/functions.php';
    }
    $auteur = avisUtilisateur($auteur_id);
    $niveau_auteur = $auteur ? avisNiveau($dossier_id, $auteur_id, $auteur['role']) : null;
    if ($niveau_auteur === null) {
        return [];
    }

    $stmt = $pdo->prepare("SELECT id, nom, prenom, role FROM users
                           WHERE actif = 1 AND id <> ? AND role NOT IN ('admin', 'lecteur_public')
                           ORDER BY nom, prenom");
    $stmt->execute([(int) $auteur_id]);

    $commission = [];
    $autres = [];
    $c = avisCommission($dossier_id);
    $membres = $c ? array_map('intval', $c) : [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $id = (int) $u['id'];
        $niveau = avisNiveau($dossier_id, $id, $u['role']);
        $autorise = ($niveau !== null && $niveau < $niveau_auteur) || avisSontPairs($dossier_id, $auteur_id, $id);
        if (!$autorise || !canAccessDossier($dossier_id, $id, $u['role'])) {
            continue;
        }
        $entree = ['nom' => trim($u['prenom'] . ' ' . $u['nom']), 'fonction' => avisFonction($dossier_id, $id, $u['role'])];
        if (in_array($id, $membres, true)) {
            $commission[$id] = $entree;
        } else {
            $autres[$id] = $entree;
        }
    }
    return $commission + $autres;
}

/**
 * Supérieur(s) direct(s) de l'auteur sur ce dossier, destinataires d'un signalement.
 * Inspecteur et cadre DAJ → chef de la commission ; au-delà → le rôle du niveau immédiatement supérieur.
 * Pas de condition d'accès préalable : le supérieur direct reçoit l'accès au dossier avec le signalement.
 *
 * @return array user_id => ['nom' => ..., 'fonction' => ...]
 */
function avisSuperieursDirects($dossier_id, $auteur_id) {
    global $pdo;
    $auteur = avisUtilisateur($auteur_id);
    $niveau = $auteur ? avisNiveau($dossier_id, $auteur_id, $auteur['role']) : null;
    if ($niveau === null) {
        return [];
    }

    $candidats = [];
    if ($niveau === 1) {
        $c = avisCommission($dossier_id);
        if ($c && ($u = avisUtilisateur($c['chef_commission_id']))) {
            $candidats[] = $u;
        }
    } elseif (isset(AVIS_ROLE_DU_NIVEAU[$niveau + 1])) {
        $stmt = $pdo->prepare('SELECT id, nom, prenom, role FROM users WHERE role = ? AND actif = 1 ORDER BY nom, prenom');
        $stmt->execute([AVIS_ROLE_DU_NIVEAU[$niveau + 1]]);
        $candidats = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $liste = [];
    foreach ($candidats as $u) {
        if ((int) $u['id'] !== (int) $auteur_id) {
            $liste[(int) $u['id']] = ['nom' => trim($u['prenom'] . ' ' . $u['nom']),
                                      'fonction' => avisFonction($dossier_id, $u['id'], $u['role'])];
        }
    }
    return $liste;
}

/** L'utilisateur peut-il ouvrir un nouvel échange (avis ou signalement) sur ce dossier ? */
function avisPeutInitier($dossier_id, $user_id) {
    return (bool) avisDestinatairesPossibles($dossier_id, $user_id) || (bool) avisSuperieursDirects($dossier_id, $user_id);
}

/* -------------------------------------------------------------------------
 * Envoi
 * ------------------------------------------------------------------------- */

/**
 * Enregistre un avis, un signalement ou une réponse, et prévient les destinataires.
 *
 * @param string   $nature    'avis' ou 'signalement' (ignoré pour une réponse)
 * @param int|null $parent_id Avis auquel on répond
 * @param string   $motif     Clé de AVIS_MOTIFS_SIGNALEMENT (signalement uniquement)
 * @return array ['ok' => bool, 'message' => string]
 */
function avisEnvoyer($dossier_id, $auteur_id, $message, array $destinataires, $parent_id = null, $nature = 'avis', $motif = null) {
    global $pdo;
    try {
        avisInstallerTables();
    } catch (Exception $e) {
        error_log('Avis : ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Erreur technique : l\'avis n\'a pas été enregistré.'];
    }

    $message = trim((string) $message);
    if ($message === '') {
        return ['ok' => false, 'message' => 'Le message est vide.'];
    }
    if (mb_strlen($message) > 5000) {
        return ['ok' => false, 'message' => 'Le message dépasse 5 000 caractères.'];
    }
    $destinataires = array_values(array_unique(array_map('intval', $destinataires)));

    if ($parent_id) {
        // Réponse : toujours permise à qui a reçu l'avis (ou l'a écrit), vers les participants de cet avis
        $stmt = $pdo->prepare('SELECT a.id, a.parent_id, a.auteur_id FROM avis_dossier a
                               WHERE a.id = ? AND a.dossier_id = ?
                                 AND (a.auteur_id = ? OR EXISTS (SELECT 1 FROM avis_destinataires ad WHERE ad.avis_id = a.id AND ad.user_id = ?))');
        $stmt->execute([(int) $parent_id, $dossier_id, $auteur_id, $auteur_id]);
        $parent = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$parent) {
            return ['ok' => false, 'message' => 'L\'avis auquel vous répondez est introuvable.'];
        }
        $stmt = $pdo->prepare('SELECT user_id FROM avis_destinataires WHERE avis_id = ?');
        $stmt->execute([$parent['id']]);
        $participants = array_map('intval', array_merge([$parent['auteur_id']], $stmt->fetchAll(PDO::FETCH_COLUMN)));
        $autorises = array_diff($participants, [(int) $auteur_id]);
        $ids = array_values(array_intersect($destinataires, $autorises));
        $parent_id = (int) ($parent['parent_id'] ?: $parent['id']);
        $nature = 'avis';
        $motif = null;
    } elseif ($nature === 'signalement') {
        // Signalement : uniquement au(x) supérieur(s) direct(s), motif obligatoire
        if (!isset(AVIS_MOTIFS_SIGNALEMENT[$motif])) {
            return ['ok' => false, 'message' => 'Choisissez le motif du signalement.'];
        }
        $ids = array_keys(avisSuperieursDirects($dossier_id, $auteur_id));
        if (!$ids) {
            return ['ok' => false, 'message' => 'Aucun supérieur direct à qui adresser ce signalement.'];
        }
        $parent_id = null;
    } else {
        // Avis : vers le bas ou entre pairs de la commission, parmi les personnes ayant accès au dossier
        $possibles = avisDestinatairesPossibles($dossier_id, $auteur_id);
        if (!$possibles) {
            return ['ok' => false, 'message' => 'Vous ne pouvez pas adresser d\'avis sur ce dossier. Utilisez le signalement à votre supérieur.'];
        }
        $ids = array_values(array_filter($destinataires, function ($id) use ($possibles) { return isset($possibles[$id]); }));
        if (count($ids) !== count(array_filter($destinataires))) {
            return ['ok' => false, 'message' => 'Un des destinataires choisis n\'est pas autorisé.'];
        }
        $nature = 'avis';
        $motif = null;
        $parent_id = null;
    }
    if (!$ids) {
        return ['ok' => false, 'message' => 'Choisissez au moins un destinataire.'];
    }

    // Réutilise la transaction de l'appelant s'il en a ouvert une
    $transaction_locale = !$pdo->inTransaction();
    try {
        if ($transaction_locale) {
            $pdo->beginTransaction();
        }
        $pdo->prepare('INSERT INTO avis_dossier (dossier_id, parent_id, auteur_id, nature, motif, message) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$dossier_id, $parent_id, $auteur_id, $nature, $motif, $message]);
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
        $place = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT CONCAT(prenom, ' ', nom) FROM users WHERE id IN ($place) ORDER BY nom");
        $stmt->execute($ids);
        $noms = implode(', ', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $quoi = $parent_id ? 'Réponse à un avis' : ($nature === 'signalement' ? 'Signalement (' . AVIS_MOTIFS_SIGNALEMENT[$motif] . ')' : 'Avis');
        addHistoriqueDossier($dossier_id, $auteur_id, 'avis_emis', $quoi . ' adressé à : ' . $noms);
        if ($transaction_locale) {
            $pdo->commit();
        }
    } catch (Exception $e) {
        if ($transaction_locale && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Avis non enregistré : ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Erreur technique : le message n\'a pas été enregistré.'];
    }

    avisNotifier($dossier_id, $auteur_id, $message, $ids, $parent_id ? 'reponse' : $nature, $motif);
    $libelle = $parent_id ? 'Réponse envoyée à ' : ($nature === 'signalement' ? 'Signalement envoyé à ' : 'Avis envoyé à ');
    return ['ok' => true, 'message' => $libelle . $noms . '.'];
}

/** @param string $type 'avis' | 'signalement' | 'reponse' */
function avisNotifier($dossier_id, $auteur_id, $message, array $ids, $type = 'avis', $motif = null) {
    global $pdo;
    try {
        $stmt = $pdo->prepare('SELECT d.numero, u.prenom, u.nom FROM dossiers d, users u WHERE d.id = ? AND u.id = ?');
        $stmt->execute([$dossier_id, $auteur_id]);
        $info = $stmt->fetch(PDO::FETCH_ASSOC);
        $auteur = trim($info['prenom'] . ' ' . $info['nom']);
        $entetes = ['reponse' => 'Réponse de ', 'signalement' => 'Signalement de ', 'avis' => 'Avis de '];
        $titre = ($entetes[$type] ?? 'Avis de ') . $auteur
               . ($type === 'signalement' && $motif ? ' (' . AVIS_MOTIFS_SIGNALEMENT[$motif] . ')' : '')
               . ' — ' . $info['numero'];
        $extrait = mb_strlen($message) > 300 ? mb_substr($message, 0, 300) . '…' : $message;

        $notif = $pdo->prepare("INSERT INTO notifications (user_id, type, titre, message, dossier_id, lue, date_creation)
                                VALUES (?, ?, ?, ?, ?, 0, NOW())");
        foreach ($ids as $uid) {
            $notif->execute([$uid, $type === 'signalement' ? 'avis_signalement' : 'avis_dossier', $titre, $extrait, $dossier_id]);
        }

        if (!function_exists('sendEmail')) {
            require_once __DIR__ . '/email.php';
        }
        $place = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT email FROM users WHERE id IN ($place) AND email IS NOT NULL AND email <> ''");
        $stmt->execute($ids);
        $lien = url('modules/dossiers/view.php?id=' . (int) $dossier_id . '#avis');
        $corps = '<p><strong>' . htmlspecialchars($titre) . '</strong></p><blockquote>' . nl2br(htmlspecialchars($extrait))
               . '</blockquote><p><a href="' . htmlspecialchars($lien) . '">Ouvrir le dossier</a></p>';
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $email) {
            sendEmail($email, 'SGDI - ' . $titre, $corps);
        }
    } catch (Exception $e) {
        error_log('Avis - notification non envoyée : ' . $e->getMessage());
    }
}

/* -------------------------------------------------------------------------
 * Lecture
 * ------------------------------------------------------------------------- */

/**
 * Avis visibles par l'utilisateur sur un dossier (écrits par lui ou qui lui sont adressés),
 * du plus ancien au plus récent. Les avis reçus sont marqués lus si $marquer_lus.
 */
function avisDuDossier($dossier_id, $user_id, $marquer_lus = true) {
    global $pdo;
    avisInstallerTables();
    $stmt = $pdo->prepare("
        SELECT a.id, a.parent_id, a.dossier_id, a.nature, a.motif, a.message, a.date_creation, a.auteur_id,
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

/* -------------------------------------------------------------------------
 * Affichage
 * ------------------------------------------------------------------------- */

function avisH($s) {
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

/** Pastille « Signalement · motif » (chaîne vide pour un avis ordinaire). */
function avisBadgeNature(array $a) {
    if (($a['nature'] ?? 'avis') !== 'signalement') {
        return '';
    }
    return ' <span class="badge bg-warning text-dark"><i class="fas fa-flag me-1" aria-hidden="true"></i>Signalement · '
         . avisH(AVIS_MOTIFS_SIGNALEMENT[$a['motif']] ?? 'Autre') . '</span>';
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

/** Un avis dans le fil : en-tête (auteur → destinataires · date), texte, bouton Répondre s'il a été reçu. */
function avisRenduMessage(array $a, $retour, $est_reponse) {
    $user_id = (int) $_SESSION['user_id'];
    $de_moi = (int) $a['auteur_id'] === $user_id;
    $classes = trim(($est_reponse ? 'ms-3 ps-2 border-start border-2 mt-2' : '') . ($a['non_lu'] ? ' fw-semibold' : ''));
    $html = '<div class="' . $classes . '">'
          . '<div class="small text-muted">'
          . ($est_reponse ? '<i class="fas fa-reply me-1" aria-hidden="true"></i>' : '')
          . ($de_moi ? 'Vous' : avisH($a['auteur_prenom'] . ' ' . $a['auteur_nom']))
          . ' → ' . avisH($a['destinataires']) . ' · ' . avisH(date('d/m/Y H:i', strtotime($a['date_creation'])))
          . avisBadgeNature($a)
          . ($a['non_lu'] ? ' <span class="badge bg-primary">Nouveau</span>' : '') . '</div>'
          . '<div class="mt-1" style="white-space:pre-wrap">' . avisH($a['message']) . '</div>';
    if (!$de_moi && $a['recu']) {
        $html .= avisFormulaireReponse($a, $retour);
    }
    return $html . '</div>';
}

/**
 * Menu déroulant à choix multiple des destinataires.
 * Le bouton résume la sélection ; l'envoi est bloqué tant qu'aucun destinataire n'est choisi.
 */
function avisMenuDestinataires($form_id, array $possibles) {
    $menu_id = $form_id . '-dest';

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
    return $html . '</div></div><script>' . $js . '</script>';
}

/**
 * Bloc « Avis sur le dossier » : fils de discussion (avis d'origine puis ses réponses),
 * suivis du formulaire « Nouvel avis » ou « Signalement ». À placer hors de tout autre <form>.
 */
function avisBloc($dossier_id, $titre = 'Avis sur le dossier') {
    $user_id = (int) $_SESSION['user_id'];
    $avis = avisDuDossier($dossier_id, $user_id);
    $possibles = avisDestinatairesPossibles($dossier_id, $user_id);
    $superieurs = avisSuperieursDirects($dossier_id, $user_id);

    if (!$possibles && !$superieurs && !$avis) {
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
            $html .= '<li class="' . ($i ? 'border-top pt-2 mt-2' : '') . '">' . avisRenduMessage($f['racine'], $retour, false);
            foreach ($f['reponses'] as $r) {
                $html .= avisRenduMessage($r, $retour, true);
            }
            $html .= '</li>';
        }
        $html .= '</ul>';
    }

    // 2. Nouvel échange : avis (vers le bas / entre pairs) et/ou signalement au supérieur direct
    if (!$possibles && !$superieurs) {
        return $html . '</div></div>';
    }
    $html .= '<form method="post" action="' . avisH(url('modules/dossiers/avis.php')) . '" id="' . $form_id . '"'
           . ($avis ? ' class="border-top pt-3"' : '') . '>'
           . '<input type="hidden" name="csrf_token" value="' . avisH(generateCSRFToken()) . '">'
           . '<input type="hidden" name="dossier_id" value="' . (int) $dossier_id . '">'
           . '<input type="hidden" name="retour" value="' . avisH($retour) . '">';

    $les_deux = $possibles && $superieurs;
    $mode_initial = $possibles ? 'avis' : 'signalement';
    $niveau = avisNiveau($dossier_id, $user_id, $_SESSION['user_role']);
    $libelle_avis = $niveau === 1 ? 'Message au cadre de la commission' : 'Avis à vos collaborateurs';
    $noms_sup = implode(', ', array_map(function ($s) { return $s['nom'] . ' (' . $s['fonction'] . ')'; }, $superieurs));

    if ($les_deux) {
        // Basculer entre les deux : la partie masquée est désactivée (ni envoyée, ni contrôlée)
        $bascule = "var f=this.form;f.querySelectorAll('[data-avis-mode]').forEach(function(s){var on=s.dataset.avisMode===this.value;"
                 . "s.hidden=!on;s.disabled=!on;},this);";
        $html .= '<div class="small fw-semibold mb-1">Type de message</div>';
        foreach (['avis' => $libelle_avis, 'signalement' => 'Signalement à ' . $noms_sup] as $mode => $libelle) {
            $rid = $form_id . '-mode-' . $mode;
            $html .= '<div class="form-check"><input class="form-check-input" type="radio" name="nature" value="' . $mode . '" id="' . $rid . '"'
                   . ($mode === $mode_initial ? ' checked' : '') . ' onchange="' . avisH($bascule) . '">'
                   . '<label class="form-check-label small" for="' . $rid . '">' . avisH($libelle) . '</label></div>';
        }
    } else {
        $html .= '<input type="hidden" name="nature" value="' . $mode_initial . '">';
    }

    $html .= '<label class="form-label small fw-semibold mt-2" for="' . $form_id . '-msg">'
           . ($les_deux ? 'Message' : ($possibles ? 'Nouvel avis' : 'Signalement à votre supérieur')) . '</label>'
           . '<textarea class="form-control mb-2" id="' . $form_id . '-msg" name="message" rows="3" maxlength="5000" required '
           . 'placeholder="Observations, points à vérifier, anomalie constatée…"></textarea>';

    if ($possibles) {
        $html .= '<fieldset data-avis-mode="avis"' . ($mode_initial === 'avis' ? '' : ' hidden disabled') . '>'
               . avisMenuDestinataires($form_id, $possibles) . '</fieldset>';
    }
    if ($superieurs) {
        $html .= '<fieldset data-avis-mode="signalement"' . ($mode_initial === 'signalement' ? '' : ' hidden disabled') . '>'
               . '<div class="small mb-2"><span class="fw-semibold">Adressé à :</span> ' . avisH($noms_sup) . '</div>'
               . '<label class="small fw-semibold mb-1" for="' . $form_id . '-motif">Motif</label>'
               . '<select class="form-select form-select-sm" id="' . $form_id . '-motif" name="motif" required>'
               . '<option value="">Choisir le motif…</option>';
        foreach (AVIS_MOTIFS_SIGNALEMENT as $cle => $libelle) {
            $html .= '<option value="' . $cle . '">' . avisH($libelle) . '</option>';
        }
        $html .= '</select></fieldset>';
    }

    return $html . '<button type="submit" class="btn btn-primary btn-sm mt-2">'
         . '<i class="fas fa-paper-plane me-1" aria-hidden="true"></i> Envoyer</button></form></div></div>';
}
