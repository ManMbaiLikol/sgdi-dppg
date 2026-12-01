<?php
/**
 * Fonctions pour la gestion du workflow "Huitaine" (8 jours)
 * Système de compte à rebours automatique avec alertes
 */

/**
 * Créer une nouvelle huitaine pour un dossier
 */
function creerHuitaine($dossier_id, $type_irregularite, $description, $user_id) {
    global $pdo;

    try {
        // Calculer la date limite (8 jours ouvrables)
        $date_limite = calculerDateLimiteHuitaine();

        // Créer la huitaine
        $sql = "INSERT INTO huitaine (dossier_id, type_irregularite, description, date_limite, created_by)
                VALUES (?, ?, ?, ?, ?)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$dossier_id, $type_irregularite, $description, $date_limite, $user_id]);

        $huitaine_id = $pdo->lastInsertId();

        // Statut actuel : mémorisé dans l'historique pour être rétabli à la régularisation
        $stmt = $pdo->prepare("SELECT statut FROM dossiers WHERE id = ?");
        $stmt->execute([$dossier_id]);
        $statut_avant_huitaine = $stmt->fetchColumn() ?: null;

        // Mettre à jour le statut du dossier
        $sql = "UPDATE dossiers SET statut = 'en_huitaine' WHERE id = ?";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$dossier_id]);

        // Enregistrer dans l'historique
        $sql = "INSERT INTO historique_huitaine (huitaine_id, action, description, user_id)
                VALUES (?, 'creation', ?, ?)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$huitaine_id, $description, $user_id]);

        // Ajouter à l'historique du dossier
        addHistoriqueDossier(
            $dossier_id,
            $user_id,
            'huitaine_creee',
            "Huitaine créée : $description",
            $statut_avant_huitaine,
            'en_huitaine'
        );

        // Créer la notification pour le demandeur
        creerNotificationHuitaine($huitaine_id, 'creation');

        return [
            'success' => true,
            'huitaine_id' => $huitaine_id,
            'date_limite' => $date_limite
        ];

    } catch (Exception $e) {
        return [
            'success' => false,
            'error' => $e->getMessage()
        ];
    }
}

/**
 * Calculer la date limite (8 jours ouvrables à partir d'aujourd'hui)
 */
function calculerDateLimiteHuitaine($date_debut = null) {
    if (!$date_debut) {
        $date_debut = new DateTime();
    } elseif (is_string($date_debut)) {
        $date_debut = new DateTime($date_debut);
    }

    $jours_ajoutes = 0;
    $date_limite = clone $date_debut;

    // Ajouter 8 jours ouvrables (du lundi au vendredi)
    while ($jours_ajoutes < 8) {
        $date_limite->modify('+1 day');

        // Vérifier si c'est un jour ouvrable (pas samedi ni dimanche)
        $jour_semaine = $date_limite->format('N'); // 1 = lundi, 7 = dimanche
        if ($jour_semaine < 6) { // Du lundi (1) au vendredi (5)
            $jours_ajoutes++;
        }
    }

    return $date_limite->format('Y-m-d H:i:s');
}

/**
 * Régulariser une huitaine
 */
function regulariserHuitaine($huitaine_id, $commentaire, $user_id) {
    global $pdo;

    try {
        // Vérifier que la huitaine existe et est en cours
        $sql = "SELECT * FROM huitaine WHERE id = ? AND statut = 'en_cours'";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$huitaine_id]);
        $huitaine = $stmt->fetch();

        if (!$huitaine) {
            return ['success' => false, 'error' => 'Huitaine introuvable ou déjà traitée'];
        }

        // Mettre à jour la huitaine
        $sql = "UPDATE huitaine
                SET statut = 'regularise',
                    date_regularisation = NOW(),
                    regularise_par = ?,
                    commentaire_regularisation = ?
                WHERE id = ?";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$user_id, $commentaire, $huitaine_id]);

        // Restaurer le statut précédent du dossier
        $sql = "UPDATE dossiers
                SET statut = COALESCE((
                    SELECT ancien_statut
                    FROM historique
                    WHERE dossier_id = ?
                    AND nouveau_statut = 'en_huitaine'
                    AND ancien_statut IS NOT NULL
                    ORDER BY date_action DESC
                    LIMIT 1
                ), statut) -- sans statut antérieur connu, le statut n'est pas vidé
                WHERE id = ?";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$huitaine['dossier_id'], $huitaine['dossier_id']]);

        // Ajouter à l'historique du dossier, avec le statut rétabli
        $stmt = $pdo->prepare("SELECT statut FROM dossiers WHERE id = ?");
        $stmt->execute([$huitaine['dossier_id']]);
        addHistoriqueDossier(
            $huitaine['dossier_id'],
            $user_id,
            'huitaine_regularisee',
            "Huitaine régularisée : $commentaire",
            'en_huitaine',
            $stmt->fetchColumn() ?: null
        );

        // Notification
        creerNotificationHuitaine($huitaine_id, 'regularise');

        return ['success' => true, 'message' => 'Huitaine régularisée avec succès'];

    } catch (Exception $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Obtenir toutes les huitaines actives
 */
function getHuitainesActives($filters = []) {
    global $pdo;

    $sql = "SELECT * FROM huitaines_actives WHERE 1=1";
    $params = [];

    if (!empty($filters['dossier_id'])) {
        $sql .= " AND dossier_id = ?";
        $params[] = $filters['dossier_id'];
    }

    if (!empty($filters['urgents_uniquement'])) {
        $sql .= " AND jours_restants <= 2";
    }

    if (!empty($filters['expires_uniquement'])) {
        $sql .= " AND jours_restants < 0";
    }

    $sql .= " ORDER BY date_limite ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchAll();
}

/**
 * Obtenir les statistiques des huitaines
 */
function getStatistiquesHuitaine() {
    global $pdo;
    static $cache = null; // Appelée par le menu et le dashboard : une seule requête par page

    if ($cache !== null) {
        return $cache;
    }

    $sql = "SELECT * FROM statistiques_huitaine";
    $stmt = $pdo->query($sql);
    $stats = $stmt->fetch();

    return $cache = [
        'en_cours' => $stats['en_cours'] ?? 0,
        'regularises' => $stats['regularises'] ?? 0,
        'rejetes' => $stats['rejetes'] ?? 0,
        'annules' => $stats['annules'] ?? 0,
        'urgents' => $stats['urgents'] ?? 0,
        'expires' => $stats['expires'] ?? 0,
        'duree_moyenne_regularisation' => round($stats['duree_moyenne_regularisation'] ?? 0, 1)
    ];
}

/**
 * Vérifier et envoyer les alertes (J-2, J-1, J)
 * À appeler par un CRON toutes les heures
 */
function verifierEtEnvoyerAlertes() {
    global $pdo;

    $alertes_envoyees = 0;

    // Récupérer toutes les huitaines actives
    $sql = "SELECT * FROM huitaine WHERE statut = 'en_cours'";
    $stmt = $pdo->query($sql);
    $huitaines = $stmt->fetchAll();

    foreach ($huitaines as $huitaine) {
        $date_limite = new DateTime($huitaine['date_limite']);
        $maintenant = new DateTime();
        $jours_restants = $maintenant->diff($date_limite)->days;
        $is_before = $maintenant < $date_limite;

        if (!$is_before) {
            $jours_restants = -$jours_restants;
        }

        // Alerte J-2
        if ($jours_restants == 2 && !$huitaine['alerte_j2_envoyee']) {
            envoyerAlerteHuitaine($huitaine['id'], 'j-2');
            $sql = "UPDATE huitaine SET alerte_j2_envoyee = 1 WHERE id = ?";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$huitaine['id']]);
            $alertes_envoyees++;
        }

        // Alerte J-1
        if ($jours_restants == 1 && !$huitaine['alerte_j1_envoyee']) {
            envoyerAlerteHuitaine($huitaine['id'], 'j-1');
            $sql = "UPDATE huitaine SET alerte_j1_envoyee = 1 WHERE id = ?";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$huitaine['id']]);
            $alertes_envoyees++;
        }

        // Alerte J (jour même)
        if ($jours_restants == 0 && !$huitaine['alerte_j_envoyee']) {
            envoyerAlerteHuitaine($huitaine['id'], 'j');
            $sql = "UPDATE huitaine SET alerte_j_envoyee = 1 WHERE id = ?";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$huitaine['id']]);
            $alertes_envoyees++;
        }
    }

    return $alertes_envoyees;
}

/**
 * Rejeter automatiquement les huitaines expirées
 * À appeler par un CRON quotidien
 */
function rejeterHuitainesExpirees() {
    global $pdo;

    $rejets = 0;

    // Récupérer les huitaines expirées
    $sql = "SELECT * FROM huitaine
            WHERE statut = 'en_cours'
            AND date_limite < NOW()";
    $stmt = $pdo->query($sql);
    $huitaines_expirees = $stmt->fetchAll();

    require_once __DIR__ . '/workflow.php';

    foreach ($huitaines_expirees as $huitaine) {
        // Une huitaine à la fois : un échec n'empêche pas de traiter les suivantes
        $transaction_locale = !$pdo->inTransaction();
        try {
            if ($transaction_locale) {
                $pdo->beginTransaction();
            }

            // 1. Le dossier est rejeté par le moteur du circuit (historique du dossier, notifications du
            //    Chef de Service et du chef de commission). Action du « système », attribuée à qui a ouvert
            //    la huitaine. Fait AVANT de clore la huitaine : le trigger after_huitaine_regularisation,
            //    s'il est installé, rejetterait sinon le dossier lui-même, sans historique ni notification.
            $stmt = $pdo->prepare('SELECT statut FROM dossiers WHERE id = ?');
            $stmt->execute([$huitaine['dossier_id']]);
            if ($stmt->fetchColumn() === 'en_huitaine') {
                $r = executerTransition('rejet_huitaine_expiree', $huitaine['dossier_id'], $huitaine['created_by'], 'systeme',
                    'Rejet automatique : délai de huitaine expiré le ' . date('d/m/Y', strtotime($huitaine['date_limite']))
                    . ' sans régularisation (' . $huitaine['type_irregularite'] . ')');
                if (!$r['ok']) {
                    throw new RuntimeException($r['message']);
                }
            }

            // 2. La huitaine est close. Selon les bases, un trigger met aussi à jour le dossier et
            //    l'historique de la huitaine : chaque écriture ci-dessous est donc sans effet si déjà faite.
            $pdo->prepare("UPDATE huitaine SET statut = 'rejete' WHERE id = ? AND statut = 'en_cours'")
                ->execute([$huitaine['id']]);
            $pdo->prepare('UPDATE dossiers SET huitaine_active_id = NULL WHERE id = ? AND huitaine_active_id = ?')
                ->execute([$huitaine['dossier_id'], $huitaine['id']]);
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM historique_huitaine WHERE huitaine_id = ? AND action = 'rejet_auto'");
            $stmt->execute([$huitaine['id']]);
            if (!$stmt->fetchColumn()) {
                $pdo->prepare("INSERT INTO historique_huitaine (huitaine_id, action, description, user_id)
                               VALUES (?, 'rejet_auto', 'Rejet automatique : délai de huitaine expiré', ?)")
                    ->execute([$huitaine['id'], $huitaine['created_by']]);
            }

            if ($transaction_locale) {
                $pdo->commit();
            }
            $rejets++;
        } catch (Exception $e) {
            if ($transaction_locale && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Huitaine ' . $huitaine['id'] . ' non rejetée : ' . $e->getMessage());
        }
    }

    return $rejets;
}

/**
 * Traitement périodique des huitaines (alertes J-2, J-1, J et rejet à expiration), sans tâche planifiée.
 *
 * Appelé à chaque page vue par un utilisateur connecté (includes/header.php), il ne s'exécute
 * réellement qu'une fois par intervalle, quel que soit le nombre d'utilisateurs : un verrou MySQL
 * empêche deux exécutions simultanées et la date du dernier passage est conservée en base.
 * Fonctionne donc en production (Railway) comme en local, sans cron à configurer.
 * Le script cron/verifier_huitaines.php reste utilisable en complément.
 */
function huitaineTraitementPeriodique($intervalle_secondes = 900) {
    global $pdo;
    if (!$pdo || $pdo->inTransaction()) {
        return;
    }
    try {
        if (!$pdo->query("SELECT GET_LOCK('sgdi_huitaine', 0)")->fetchColumn()) {
            return; // une autre page s'en occupe en ce moment
        }
        try {
            // Table créée au premier passage (hors transaction : un CREATE TABLE valide la transaction en cours)
            if (!$pdo->query("SHOW TABLES LIKE 'taches_planifiees'")->fetchColumn()) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS taches_planifiees (
                    nom VARCHAR(50) PRIMARY KEY,
                    derniere_execution DATETIME NOT NULL,
                    resultat VARCHAR(255) NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            }
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM taches_planifiees
                                   WHERE nom = 'huitaine' AND derniere_execution > NOW() - INTERVAL ? SECOND");
            $stmt->execute([(int) $intervalle_secondes]);
            if ($stmt->fetchColumn()) {
                return; // déjà fait récemment
            }
            // Date enregistrée AVANT le traitement : une erreur ne provoque pas de nouvel essai à chaque page
            $pdo->exec("INSERT INTO taches_planifiees (nom, derniere_execution) VALUES ('huitaine', NOW())
                        ON DUPLICATE KEY UPDATE derniere_execution = NOW()");

            $alertes = verifierEtEnvoyerAlertes();
            $rejets = rejeterHuitainesExpirees();
            $pdo->prepare("UPDATE taches_planifiees SET resultat = ? WHERE nom = 'huitaine'")
                ->execute(["$alertes alerte(s), $rejets rejet(s)"]);
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('sgdi_huitaine')");
        }
    } catch (Exception $e) {
        // Ne jamais empêcher l'affichage d'une page
        error_log('Traitement périodique des huitaines : ' . $e->getMessage());
    }
}

/**
 * Envoyer une alerte pour une huitaine
 */
function envoyerAlerteHuitaine($huitaine_id, $type_alerte) {
    global $pdo;

    // Récupérer les informations de la huitaine
    $sql = "SELECT h.*, d.numero, d.nom_demandeur, d.email_demandeur
            FROM huitaine h
            INNER JOIN dossiers d ON h.dossier_id = d.id
            WHERE h.id = ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$huitaine_id]);
    $huitaine = $stmt->fetch();

    if (!$huitaine) return false;

    // Enregistrer dans l'historique
    $sql = "INSERT INTO historique_huitaine (huitaine_id, action, description)
            VALUES (?, ?, ?)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$huitaine_id, 'alerte_' . str_replace('-', '', $type_alerte), "Alerte $type_alerte envoyée"]);

    // Créer l'alerte email pour le demandeur
    if (!empty($huitaine['email_demandeur'])) {
        creerAlerteEmail($huitaine_id, $type_alerte, $huitaine['email_demandeur'], $huitaine);
    }

    // Créer la notification in-app pour le chef de service
    creerNotificationInApp($huitaine_id, $type_alerte, $huitaine['created_by']);

    return true;
}

/**
 * Créer une notification pour la huitaine
 */
function creerNotificationHuitaine($huitaine_id, $type) {
    global $pdo;

    // Récupérer les infos
    $sql = "SELECT h.*, d.numero, d.nom_demandeur, u.email
            FROM huitaine h
            INNER JOIN dossiers d ON h.dossier_id = d.id
            INNER JOIN users u ON h.created_by = u.id
            WHERE h.id = ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$huitaine_id]);
    $huitaine = $stmt->fetch();

    if (!$huitaine) return;

    $messages = [
        'creation' => "Une huitaine a été créée pour le dossier {$huitaine['numero']}",
        'regularise' => "La huitaine du dossier {$huitaine['numero']} a été régularisée",
        'rejete' => "Le dossier {$huitaine['numero']} a été rejeté (huitaine expirée)"
    ];

    $message = $messages[$type] ?? "Action sur huitaine : $type";
    $titres = ['creation' => 'Huitaine ouverte', 'regularise' => 'Huitaine régularisée', 'rejete' => 'Huitaine expirée'];
    huitaineNotifier($huitaine, ($titres[$type] ?? 'Huitaine') . ' — ' . $huitaine['numero'], $message, 'huitaine_' . $type);
}

/**
 * Personnes à prévenir pour une huitaine : qui l'a ouverte, le(s) Chef(s) de Service
 * et les membres de la commission du dossier.
 */
function huitaineDestinataires(array $huitaine) {
    global $pdo;
    $ids = [(int) $huitaine['created_by']];
    foreach ($pdo->query("SELECT id FROM users WHERE role = 'chef_service' AND actif = 1")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $ids[] = (int) $id;
    }
    $stmt = $pdo->prepare('SELECT chef_commission_id, cadre_dppg_id, cadre_daj_id FROM commissions WHERE dossier_id = ?');
    $stmt->execute([$huitaine['dossier_id']]);
    if ($c = $stmt->fetch(PDO::FETCH_NUM)) {
        $ids = array_merge($ids, array_map('intval', $c));
    }
    return array_values(array_unique(array_filter($ids)));
}

/** Notification in-app (cloche) aux personnes concernées par une huitaine. */
function huitaineNotifier(array $huitaine, $titre, $message, $type) {
    global $pdo;
    try {
        $stmt = $pdo->prepare("INSERT INTO notifications (user_id, type, titre, message, dossier_id, lue, date_creation)
                               VALUES (?, ?, ?, ?, ?, 0, NOW())");
        foreach (huitaineDestinataires($huitaine) as $uid) {
            $stmt->execute([$uid, $type, $titre, $message, $huitaine['dossier_id']]);
        }
    } catch (Exception $e) {
        error_log('Notification huitaine non créée : ' . $e->getMessage());
    }
}

/**
 * Créer une alerte email
 */
function creerAlerteEmail($huitaine_id, $type_alerte, $email, $huitaine) {
    global $pdo;

    $sql = "INSERT INTO alertes_huitaine (huitaine_id, type_alerte, destinataire_email, canal)
            VALUES (?, ?, ?, 'email')";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$huitaine_id, $type_alerte, $email]);

    // Charger le système d'email
    require_once __DIR__ . '/email.php';

    // Calculer les jours restants
    $date_limite = new DateTime($huitaine['date_limite']);
    $maintenant = new DateTime();
    $diff = $maintenant->diff($date_limite);
    $jours_restants = $diff->days;

    if ($maintenant > $date_limite) {
        $jours_restants = -$jours_restants;
    }

    // Préparer le sujet selon le type d'alerte
    $urgence_label = ($type_alerte === 'j' || $jours_restants <= 0) ? 'URGENT' : 'Rappel';
    $subject = "[$urgence_label] Délai de huitaine - Dossier " . $huitaine['numero'];

    // Préparer le corps de l'email avec le template
    $body = getEmailTemplate('huitaine_alert', [
        'numero' => $huitaine['numero'],
        'nom_demandeur' => $huitaine['nom_demandeur'],
        'jours_restants' => max(0, $jours_restants), // Ne pas afficher de négatif
        'date_limite' => date('d/m/Y à H:i', strtotime($huitaine['date_limite'])),
        'motif_huitaine' => $huitaine['description'] ?? 'Régularisation nécessaire',
        // Le demandeur n'a pas de compte : lien vers le suivi public de son dossier
        'url_dossier' => url('modules/registre_public/suivi.php?numero=' . rawurlencode($huitaine['numero']))
    ]);

    // Envoyer l'email réellement
    $sent = sendEmail($email, $subject, $body, true);

    // Logger le résultat
    if (!$sent) {
        error_log("Échec envoi email huitaine ID: $huitaine_id vers $email");
    }

    return $sent;
}

/**
 * Créer une notification in-app
 */
function creerNotificationInApp($huitaine_id, $type_alerte, $user_id) {
    global $pdo;

    $sql = "INSERT INTO alertes_huitaine (huitaine_id, type_alerte, destinataire_user_id, canal)
            VALUES (?, ?, ?, 'in_app')";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$huitaine_id, $type_alerte, $user_id]);

    // Visible dans la cloche des notifications (la table alertes_huitaine n'est qu'un journal)
    $stmt = $pdo->prepare('SELECT h.*, d.numero FROM huitaine h JOIN dossiers d ON d.id = h.dossier_id WHERE h.id = ?');
    $stmt->execute([$huitaine_id]);
    if ($huitaine = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $libelles = ['j-2' => 'plus que 2 jours', 'j-1' => 'plus qu\'1 jour', 'j' => 'dernier jour'];
        huitaineNotifier($huitaine,
            'Huitaine : ' . ($libelles[$type_alerte] ?? $type_alerte) . ' — ' . $huitaine['numero'],
            'Le délai de régularisation du dossier ' . $huitaine['numero'] . ' expire le '
            . date('d/m/Y à H:i', strtotime($huitaine['date_limite'])) . '. Sans régularisation, le dossier sera rejeté automatiquement.',
            'huitaine_alerte');
    }
}

/**
 * Obtenir le badge CSS selon les jours restants
 */
function getHuitaineBadgeClass($jours_restants) {
    if ($jours_restants < 0) return 'danger';
    if ($jours_restants <= 1) return 'danger';
    if ($jours_restants <= 2) return 'warning';
    return 'info';
}

/**
 * Formater le texte du compte à rebours
 */
function formatCompteARebours($jours_restants, $heures_restantes) {
    if ($jours_restants < 0) {
        return 'EXPIRÉ (' . abs($jours_restants) . ' jour(s) de retard)';
    }

    if ($jours_restants == 0) {
        if ($heures_restantes < 0) {
            return 'EXPIRÉ (aujourd\'hui)';
        }
        return 'Expire aujourd\'hui (' . $heures_restantes . 'h restantes)';
    }

    if ($jours_restants == 1) {
        return 'Expire demain';
    }

    return $jours_restants . ' jours restants';
}

/**
 * Obtenir l'historique d'une huitaine
 */
function getHistoriqueHuitaine($huitaine_id) {
    global $pdo;

    $sql = "SELECT hh.*, u.nom, u.prenom
            FROM historique_huitaine hh
            LEFT JOIN users u ON hh.user_id = u.id
            WHERE hh.huitaine_id = ?
            ORDER BY hh.date_action DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$huitaine_id]);

    return $stmt->fetchAll();
}
