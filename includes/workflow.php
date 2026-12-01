<?php
/**
 * SGDI - Moteur du circuit d'instruction
 *
 * Source unique de vérité pour les changements de statut d'un dossier :
 *   - quelles transitions existent (depuis quel statut, vers quel statut) ;
 *   - qui peut les déclencher (rôle de compte OU fonction tenue dans la commission du dossier) ;
 *   - si un motif est obligatoire ;
 *   - qui est notifié ensuite.
 *
 * Règles métier validées (décembre 2026) :
 *   - Seul le Ministre (cabinet) rejette définitivement un dossier ; les viseurs renvoient.
 *   - L'analyse DAJ et l'inspection peuvent se faire en parallèle ; la validation
 *     de la commission exige les deux.
 *   - Le Directeur peut renvoyer au Sous-Directeur ou directement au Chef de Service.
 *   - Ordre normal : commission → note de frais → paiement ; un paiement anticipé
 *     (avant commission) est admis avec motif.
 *
 * Toute page qui fait avancer, renvoyer ou rejeter un dossier doit passer par
 * executerTransition(). Les pages gardent leurs traitements propres (enregistrer
 * un paiement, une fiche, une décision…), mais le statut, l'historique, le visa
 * et les notifications sont gérés ici, de façon identique partout.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/functions.php';

/* -------------------------------------------------------------------------
 * Intervenants
 *
 * Un intervenant est soit un rôle de compte (ex. 'billeteur'), soit une
 * fonction tenue sur CE dossier :
 *   'commission:chef'  → chef de la commission du dossier, quel que soit son rôle de compte
 *   'commission:dppg'  → cadre DPPG (inspecteur) de la commission du dossier
 *   'commission:daj'   → cadre DAJ de la commission du dossier
 *   'systeme'          → tâche automatique (cron huitaine), jamais un utilisateur
 * ------------------------------------------------------------------------- */

/** Statuts pendant lesquels l'instruction technique est en cours (huitaine possible). */
const WF_STATUTS_INSTRUCTION = ['en_cours', 'note_transmise', 'paye', 'analyse_daj', 'inspecte', 'validation_commission'];

/** Statuts de création, avant paiement. */
const WF_STATUTS_AVANT_PAIEMENT = ['brouillon', 'cree', 'en_cours', 'note_transmise'];

/**
 * Table des transitions.
 *
 * Clés de chaque transition :
 *   libelle     Texte du bouton
 *   etape       Étape du circuit (1 à 11), pour l'affichage
 *   depuis      Statuts de départ acceptés
 *   vers        Statut d'arrivée (chaîne) ou callable($dossier) qui le calcule
 *   par         Intervenants autorisés (voir ci-dessus)
 *   motif       true si un motif écrit est obligatoire
 *   type        'avance' | 'renvoi' | 'rejet' | 'decision' (couleur du bouton, comptage des délais)
 *   visa        Si renseigné, une ligne est ajoutée dans la table visas : [rôle visa, action]
 *   condition   callable($dossier) → null si OK, sinon message expliquant le blocage
 *   notifier    Intervenants à prévenir une fois la transition faite
 */
function workflowTransitions() {
    static $t = null;
    if ($t !== null) {
        return $t;
    }

    $t = [

        /* ---------- Étape 4 : paiement ---------- */
        'enregistrer_paiement' => [
            'libelle' => 'Enregistrer le paiement',
            'etape' => 4,
            'depuis' => WF_STATUTS_AVANT_PAIEMENT,
            'vers' => 'paye',
            'par' => ['billeteur'],
            'type' => 'avance',
            'condition' => function ($d) {
                return wfCommission($d['id']) ? null : 'La commission doit être constituée avant le paiement.';
            },
            'notifier' => ['commission:chef', 'commission:dppg', 'commission:daj', 'chef_service'],
        ],
        /* Cas de force majeure ou dossier avancé : paiement reçu avant la constitution de la commission.
         * Le motif est obligatoire et le Chef de Service est prévenu pour constituer la commission.
         * L'analyse DAJ et l'inspection restent bloquées tant que la commission n'existe pas,
         * puisqu'elles sont réservées aux membres de la commission du dossier. */
        'enregistrer_paiement_anticipe' => [
            'libelle' => 'Enregistrer un paiement anticipé (commission non constituée)',
            'etape' => 4,
            'depuis' => WF_STATUTS_AVANT_PAIEMENT,
            'vers' => 'paye',
            'par' => ['billeteur'],
            'motif' => true,
            'type' => 'avance',
            'condition' => function ($d) {
                return wfCommission($d['id']) ? 'La commission est constituée : utilisez l\'enregistrement normal du paiement.' : null;
            },
            'notifier' => ['chef_service'],
        ],

        /* ---------- Étape 5 : analyse juridique ---------- */
        'terminer_analyse_daj' => [
            'libelle' => 'Transmettre l\'analyse juridique',
            'etape' => 5,
            'depuis' => ['paye'],
            'vers' => 'analyse_daj',
            'par' => ['commission:daj'],
            'type' => 'avance',
            'notifier' => ['commission:dppg', 'commission:chef'],
        ],

        /* ---------- Étapes 6-7 : contrôle et inspection ----------
         * L'inspection peut être menée avant ou après l'analyse DAJ (travail en parallèle). */
        'soumettre_inspection' => [
            'libelle' => 'Soumettre le rapport d\'inspection',
            'etape' => 7,
            'depuis' => ['paye', 'analyse_daj'],
            'vers' => 'inspecte',
            'par' => ['commission:dppg'],
            'type' => 'avance',
            'condition' => function ($d) {
                return wfExiste('SELECT 1 FROM inspections WHERE dossier_id = ?', [$d['id']])
                    || wfExiste("SELECT 1 FROM fiches_inspection WHERE dossier_id = ?", [$d['id']])
                    ? null : 'Aucun rapport ni fiche d\'inspection n\'est enregistré pour ce dossier.';
            },
            'notifier' => ['commission:chef'],
        ],

        /* ---------- Étape 8 : validation par le chef de commission ---------- */
        'valider_inspection' => [
            'libelle' => 'Valider le rapport d\'inspection',
            'etape' => 8,
            'depuis' => ['inspecte'],
            'vers' => 'validation_commission',
            'par' => ['commission:chef'],
            'type' => 'avance',
            'condition' => function ($d) {
                return wfExiste('SELECT 1 FROM analyses_daj WHERE dossier_id = ? AND statut_analyse <> \'en_cours\'', [$d['id']])
                    ? null : 'L\'analyse juridique DAJ doit être transmise avant la validation de la commission.';
            },
            'notifier' => ['chef_service'],
        ],
        'renvoyer_inspection' => [
            'libelle' => 'Renvoyer à l\'inspecteur',
            'etape' => 8,
            'depuis' => ['inspecte'],
            'vers' => 'wfStatutRetourInstruction',
            'par' => ['commission:chef'],
            'motif' => true,
            'type' => 'renvoi',
            'notifier' => ['commission:dppg'],
        ],

        /* ---------- Étape 9 : circuit des visas ---------- */
        'visa_chef_service' => [
            'libelle' => 'Apposer le visa (1/3)',
            'etape' => 9,
            'depuis' => ['validation_commission'],
            'vers' => 'visa_chef_service',
            'par' => ['chef_service'],
            'type' => 'avance',
            'visa' => ['chef_service', 'approuve'],
            'notifier' => ['sous_directeur'],
        ],
        'renvoi_chef_service' => [
            'libelle' => 'Renvoyer à la commission',
            'etape' => 9,
            'depuis' => ['validation_commission'],
            'vers' => 'inspecte',
            'par' => ['chef_service'],
            'motif' => true,
            'type' => 'renvoi',
            'visa' => ['chef_service', 'demande_modification'],
            'notifier' => ['commission:chef', 'commission:dppg'],
        ],

        'visa_sous_directeur' => [
            'libelle' => 'Apposer le visa (2/3)',
            'etape' => 9,
            'depuis' => ['visa_chef_service'],
            'vers' => 'visa_sous_directeur',
            'par' => ['sous_directeur'],
            'type' => 'avance',
            'visa' => ['sous_directeur', 'approuve'],
            'notifier' => ['directeur'],
        ],
        'renvoi_sous_directeur' => [
            'libelle' => 'Renvoyer au Chef de Service',
            'etape' => 9,
            'depuis' => ['visa_chef_service'],
            'vers' => 'validation_commission',
            'par' => ['sous_directeur'],
            'motif' => true,
            'type' => 'renvoi',
            'visa' => ['sous_directeur', 'demande_modification'],
            'notifier' => ['chef_service'],
        ],

        'visa_directeur' => [
            'libelle' => 'Apposer le visa (3/3) et transmettre au Ministre',
            'etape' => 9,
            'depuis' => ['visa_sous_directeur'],
            'vers' => 'visa_directeur',
            'par' => ['directeur'],
            'type' => 'avance',
            'visa' => ['directeur', 'approuve'],
            'notifier' => ['cabinet'],
        ],
        'renvoi_directeur' => [
            'libelle' => 'Renvoyer au Sous-Directeur',
            'etape' => 9,
            'depuis' => ['visa_sous_directeur'],
            'vers' => 'visa_chef_service',
            'par' => ['directeur'],
            'motif' => true,
            'type' => 'renvoi',
            'visa' => ['directeur', 'demande_modification'],
            'notifier' => ['sous_directeur'],
        ],
        'renvoi_directeur_chef_service' => [
            'libelle' => 'Renvoyer au Chef de Service',
            'etape' => 9,
            'depuis' => ['visa_sous_directeur'],
            'vers' => 'validation_commission',
            'par' => ['directeur'],
            'motif' => true,
            'type' => 'renvoi',
            'visa' => ['directeur', 'demande_modification'],
            'notifier' => ['chef_service', 'sous_directeur'],
        ],

        /* ---------- Étape 10 : décision ministérielle ---------- */
        'decision_approuver' => [
            'libelle' => 'Approuver (autoriser l\'implantation)',
            'etape' => 10,
            'depuis' => ['visa_directeur'],
            'vers' => 'autorise',
            'par' => ['cabinet'],
            'type' => 'decision',
            'notifier' => ['directeur', 'sous_directeur', 'chef_service', 'commission:chef'],
        ],
        'decision_refuser' => [
            'libelle' => 'Refuser',
            'etape' => 10,
            'depuis' => ['visa_directeur'],
            'vers' => 'rejete',
            'par' => ['cabinet'],
            'motif' => true,
            'type' => 'rejet',
            'notifier' => ['directeur', 'sous_directeur', 'chef_service', 'commission:chef'],
        ],
        'renvoi_cabinet' => [
            'libelle' => 'Renvoyer au Directeur pour complément',
            'etape' => 10,
            'depuis' => ['visa_directeur'],
            'vers' => 'visa_sous_directeur',
            'par' => ['cabinet'],
            'motif' => true,
            'type' => 'renvoi',
            'notifier' => ['directeur'],
        ],

        /* ---------- Huitaine (pièces manquantes) ----------
         * L'ouverture et la régularisation restent gérées par includes/huitaine_functions.php,
         * qui mémorise le statut d'avant ; ces entrées servent au contrôle des droits
         * et au rejet automatique. */
        'ouvrir_huitaine' => [
            'libelle' => 'Ouvrir une huitaine',
            'etape' => null,
            'depuis' => WF_STATUTS_INSTRUCTION,
            'vers' => 'en_huitaine',
            'par' => ['chef_service', 'commission:chef', 'commission:dppg', 'commission:daj'],
            'motif' => true,
            'type' => 'renvoi',
            'notifier' => ['chef_service', 'commission:chef'],
        ],
        'rejet_huitaine_expiree' => [
            'libelle' => 'Rejet automatique (huitaine expirée)',
            'etape' => null,
            'depuis' => ['en_huitaine'],
            'vers' => 'rejete',
            'par' => ['systeme'],
            'motif' => true,
            'type' => 'rejet',
            'notifier' => ['chef_service', 'commission:chef'],
        ],
    ];

    return $t;
}

/* -------------------------------------------------------------------------
 * Fonctions utilitaires
 * ------------------------------------------------------------------------- */

/** Commission du dossier (mise en cache pour la durée de la requête). */
function wfCommission($dossier_id) {
    global $pdo;
    static $cache = [];
    if (!array_key_exists($dossier_id, $cache)) {
        $stmt = $pdo->prepare('SELECT chef_commission_id, cadre_dppg_id, cadre_daj_id FROM commissions WHERE dossier_id = ?');
        $stmt->execute([$dossier_id]);
        $cache[$dossier_id] = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    return $cache[$dossier_id];
}

function wfExiste($sql, array $params) {
    global $pdo;
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return (bool) $stmt->fetchColumn();
    } catch (Exception $e) {
        error_log('Workflow - contrôle impossible : ' . $e->getMessage());
        return false;
    }
}

/**
 * Statut de retour quand l'inspection est à refaire :
 * on revient après l'analyse DAJ si elle a été transmise, sinon au statut « payé ».
 */
function wfStatutRetourInstruction($dossier) {
    return wfExiste('SELECT 1 FROM analyses_daj WHERE dossier_id = ? AND statut_analyse <> \'en_cours\'', [$dossier['id']])
        ? 'analyse_daj' : 'paye';
}

/** L'utilisateur tient-il ce rôle de compte ou cette fonction sur le dossier ? */
function wfEstIntervenant($intervenant, $dossier_id, $user_id, $role) {
    if ($intervenant === 'systeme') {
        return $role === 'systeme';
    }
    if (strpos($intervenant, 'commission:') === 0) {
        $c = wfCommission($dossier_id);
        if (!$c) {
            return false;
        }
        $colonnes = ['commission:chef' => 'chef_commission_id', 'commission:dppg' => 'cadre_dppg_id', 'commission:daj' => 'cadre_daj_id'];
        $col = $colonnes[$intervenant] ?? null;
        return $col && (int) $c[$col] === (int) $user_id;
    }
    return $role === $intervenant;
}

/** Identifiants des utilisateurs actifs correspondant à un intervenant sur le dossier. */
function wfUtilisateursIntervenant($intervenant, $dossier_id) {
    global $pdo;
    if ($intervenant === 'systeme') {
        return [];
    }
    if (strpos($intervenant, 'commission:') === 0) {
        $c = wfCommission($dossier_id);
        $colonnes = ['commission:chef' => 'chef_commission_id', 'commission:dppg' => 'cadre_dppg_id', 'commission:daj' => 'cadre_daj_id'];
        return ($c && isset($colonnes[$intervenant])) ? [(int) $c[$colonnes[$intervenant]]] : [];
    }
    $stmt = $pdo->prepare('SELECT id FROM users WHERE role = ? AND actif = 1');
    $stmt->execute([$intervenant]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function wfStatutCible(array $transition, array $dossier) {
    $vers = $transition['vers'];
    return is_string($vers) && !function_exists($vers) ? $vers : call_user_func($vers, $dossier);
}

/** L'utilisateur préside-t-il au moins une commission (quel que soit son rôle de compte) ? */
function wfPresideUneCommission($user_id) {
    return wfExiste('SELECT 1 FROM commissions WHERE chef_commission_id = ? LIMIT 1', [(int) $user_id]);
}

/**
 * Garde d'entrée de l'espace « chef de commission » : rôle chef_commission OU président
 * d'au moins une commission (Sous-Directeur, Chef de Service, Billeteur désignés).
 * Chaque page filtre ensuite sur les seuls dossiers que l'utilisateur préside.
 */
function exigerChefDeCommission() {
    requireLogin();
    if (($_SESSION['user_role'] ?? '') !== 'chef_commission' && !wfPresideUneCommission($_SESSION['user_id'])) {
        redirect(url('dashboard.php'), 'Espace réservé aux chefs de commission.', 'error');
    }
}

/* -------------------------------------------------------------------------
 * API publique
 * ------------------------------------------------------------------------- */

/**
 * Vérifie qu'une transition est permise maintenant.
 *
 * @return true|string  true si permise, sinon le motif du refus (affichable tel quel)
 */
function peutExecuterTransition($code, array $dossier, $user_id, $role) {
    $transitions = workflowTransitions();
    if (!isset($transitions[$code])) {
        return 'Action inconnue.';
    }
    $t = $transitions[$code];

    if (!in_array($dossier['statut'], $t['depuis'], true)) {
        return 'Cette action n\'est pas possible au statut « ' . getStatutLabel($dossier['statut']) . ' ».';
    }

    $autorise = false;
    foreach ($t['par'] as $intervenant) {
        if (wfEstIntervenant($intervenant, $dossier['id'], $user_id, $role)) {
            $autorise = true;
            break;
        }
    }
    if (!$autorise) {
        return 'Vous n\'êtes pas habilité à effectuer cette action sur ce dossier.';
    }

    if (isset($t['condition'])) {
        $blocage = call_user_func($t['condition'], $dossier);
        if ($blocage) {
            return $blocage;
        }
    }
    return true;
}

/**
 * Actions disponibles pour cet utilisateur sur ce dossier (pour le panneau d'actions).
 *
 * @return array code => ['transition' => array, 'bloque' => null|string]
 *         Les actions dont l'utilisateur est habilité mais dont une condition manque
 *         sont renvoyées avec leur motif de blocage, pour l'expliquer à l'écran.
 */
function transitionsDisponibles(array $dossier, $user_id, $role) {
    $resultat = [];
    foreach (workflowTransitions() as $code => $t) {
        if (!in_array($dossier['statut'], $t['depuis'], true) || in_array('systeme', $t['par'], true)) {
            continue;
        }
        $habilite = false;
        foreach ($t['par'] as $intervenant) {
            if (wfEstIntervenant($intervenant, $dossier['id'], $user_id, $role)) {
                $habilite = true;
                break;
            }
        }
        if (!$habilite) {
            continue;
        }
        $blocage = isset($t['condition']) ? call_user_func($t['condition'], $dossier) : null;
        $resultat[$code] = ['transition' => $t, 'bloque' => $blocage ?: null];
    }
    return $resultat;
}

/**
 * Exécute une transition : contrôle, statut, historique, visa, notifications.
 *
 * Le dossier est verrouillé pendant l'opération : deux clics simultanés
 * (ou deux viseurs) ne peuvent pas faire avancer le dossier deux fois.
 * Si l'appelant a déjà ouvert une transaction, elle est réutilisée et il
 * lui revient de la valider (permet d'enregistrer paiement + statut ensemble).
 *
 * @param string $code     Clé de workflowTransitions()
 * @param int    $user_id  Auteur (0 pour le système)
 * @param string $role     Rôle de compte de l'auteur, ou 'systeme'
 * @param string $motif    Motif / observations saisis
 * @return array ['ok' => bool, 'message' => string, 'ancien' => ?string, 'nouveau' => ?string]
 */
function executerTransition($code, $dossier_id, $user_id, $role, $motif = '') {
    global $pdo;

    $transitions = workflowTransitions();
    if (!isset($transitions[$code])) {
        return ['ok' => false, 'message' => 'Action inconnue.', 'ancien' => null, 'nouveau' => null];
    }
    $t = $transitions[$code];
    $motif = trim((string) $motif);

    if (!empty($t['motif']) && $motif === '') {
        return ['ok' => false, 'message' => 'Un motif est obligatoire pour cette action.', 'ancien' => null, 'nouveau' => null];
    }

    $transaction_locale = !$pdo->inTransaction();
    try {
        if ($transaction_locale) {
            $pdo->beginTransaction();
        }

        // Verrouiller la ligne : le statut lu ne peut plus changer sous nos pieds
        $stmt = $pdo->prepare('SELECT * FROM dossiers WHERE id = ? FOR UPDATE');
        $stmt->execute([$dossier_id]);
        $dossier = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$dossier) {
            throw new RuntimeException('Dossier introuvable.');
        }

        $controle = peutExecuterTransition($code, $dossier, $user_id, $role);
        if ($controle !== true) {
            throw new RuntimeException($controle);
        }

        $ancien = $dossier['statut'];
        $nouveau = wfStatutCible($t, $dossier);

        $pdo->prepare('UPDATE dossiers SET statut = ?, date_modification = NOW() WHERE id = ?')
            ->execute([$nouveau, $dossier_id]);

        $description = $t['libelle'] . ' : ' . getStatutLabel($ancien) . ' → ' . getStatutLabel($nouveau)
                     . ($motif !== '' ? ' — ' . $motif : '');
        $pdo->prepare('INSERT INTO historique (dossier_id, action, description, ancien_statut, nouveau_statut, user_id)
                       VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$dossier_id, 'wf_' . $code, $description, $ancien, $nouveau, (int) $user_id]);

        if (!empty($t['visa'])) {
            $pdo->prepare('INSERT INTO visas (dossier_id, user_id, role, action, observations) VALUES (?, ?, ?, ?, ?)')
                ->execute([$dossier_id, (int) $user_id, $t['visa'][0], $t['visa'][1], $motif !== '' ? $motif : null]);
        }

        if ($transaction_locale) {
            $pdo->commit();
        }
    } catch (Exception $e) {
        if ($transaction_locale && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $message = $e instanceof RuntimeException ? $e->getMessage() : 'Erreur technique : l\'action n\'a pas été enregistrée.';
        if (!($e instanceof RuntimeException)) {
            error_log("Workflow $code sur dossier $dossier_id : " . $e->getMessage());
        }
        return ['ok' => false, 'message' => $message, 'ancien' => null, 'nouveau' => null];
    }

    // Une notification qui échoue ne doit jamais annuler l'action métier.
    // Action du système (ex. rejet de huitaine) : elle est attribuée à un utilisateur pour l'historique,
    // mais celui-ci n'en est pas l'auteur et doit donc aussi être prévenu.
    wfNotifier($t, $dossier, $nouveau, $role === 'systeme' ? 0 : (int) $user_id, $motif);

    return ['ok' => true, 'message' => $t['libelle'] . ' : enregistré.', 'ancien' => $ancien, 'nouveau' => $nouveau];
}

/**
 * Notifications in-app (et e-mail si activé) aux intervenants suivants.
 * L'auteur de l'action n'est jamais notifié de sa propre action.
 */
function wfNotifier(array $t, array $dossier, $nouveau_statut, $auteur_id, $motif) {
    global $pdo;
    if (empty($t['notifier'])) {
        return;
    }

    $destinataires = [];
    foreach ($t['notifier'] as $intervenant) {
        foreach (wfUtilisateursIntervenant($intervenant, $dossier['id']) as $uid) {
            if ($uid !== $auteur_id) {
                $destinataires[$uid] = true;
            }
        }
    }
    if (!$destinataires) {
        return;
    }

    $titre = $t['libelle'] . ' — ' . $dossier['numero'];
    $message = 'Le dossier ' . $dossier['numero'] . ' (' . $dossier['nom_demandeur'] . ') est passé au statut « '
             . getStatutLabel($nouveau_statut) . ' ».' . ($motif !== '' ? ' Motif : ' . $motif : '');
    $type = 'wf_' . ($t['type'] ?? 'info');

    try {
        $stmt = $pdo->prepare('INSERT INTO notifications (user_id, type, titre, message, dossier_id, lue, date_creation)
                               VALUES (?, ?, ?, ?, ?, 0, NOW())');
        foreach (array_keys($destinataires) as $uid) {
            $stmt->execute([$uid, $type, $titre, $message, $dossier['id']]);
        }
    } catch (Exception $e) {
        error_log('Workflow - notification in-app non créée : ' . $e->getMessage());
    }

    // E-mail : sendEmail() respecte config/email.php (désactivé = journalisé seulement)
    try {
        if (!function_exists('sendEmail')) {
            require_once __DIR__ . '/email.php';
        }
        $ids = array_keys($destinataires);
        $place = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT email FROM users WHERE id IN ($place) AND email IS NOT NULL AND email <> ''");
        $stmt->execute($ids);
        $lien = url('modules/dossiers/view.php?id=' . (int) $dossier['id']);
        $corps = '<p>' . htmlspecialchars($message) . '</p><p><a href="' . htmlspecialchars($lien) . '">Ouvrir le dossier</a></p>';
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $email) {
            sendEmail($email, 'SGDI - ' . $titre, $corps);
        }
    } catch (Exception $e) {
        error_log('Workflow - e-mail non envoyé : ' . $e->getMessage());
    }
}
