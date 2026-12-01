<?php
/**
 * SGDI - Délais par étape et relances automatiques
 *
 * Chaque étape de l'instruction a un délai indicatif (WF_DELAIS, en jours calendaires).
 * Quand un dossier dépasse ce délai à son étape :
 *   - la personne qui doit agir reçoit une relance, puis un rappel chaque semaine ;
 *   - à deux fois le délai, son supérieur direct est informé (une seule fois par étape).
 * Le compteur repart à chaque changement d'étape (date du dernier changement de statut).
 *
 * Exécuté au plus toutes les 6 heures depuis l'en-tête des pages (aucun cron requis),
 * comme le traitement des huitaines.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/workflow.php';

/** Délai indicatif de chaque étape, en jours. Modifier ici pour ajuster. */
const WF_DELAIS = [
    'paye' => 15,                   // analyse juridique et inspection
    'analyse_daj' => 15,            // inspection
    'inspecte' => 7,                // validation par le chef de commission
    'validation_commission' => 5,   // visa Chef de Service
    'visa_chef_service' => 5,       // visa Sous-Directeur
    'visa_sous_directeur' => 5,     // visa Directeur
    'visa_directeur' => 15,         // décision ministérielle
];

/** Intervalle entre deux rappels, en jours. */
const WF_RAPPEL_JOURS = 7;

/**
 * Supérieur direct de chaque intervenant, informé quand le retard atteint deux fois le délai.
 * Pas d'escalade au-delà du Directeur (le Cabinet n'est pas relancé par l'application).
 */
const WF_SUPERIEUR = [
    'commission:dppg' => 'commission:chef',
    'commission:daj' => 'commission:chef',
    'commission:chef' => 'chef_service',
    'billeteur' => 'chef_service',
    'chef_service' => 'sous_directeur',
    'sous_directeur' => 'directeur',
];

/**
 * Retard du dossier à son étape, ou null si l'étape n'a pas de délai ou n'est pas dépassée.
 * @return array|null ['jours' => ancienneté, 'delai' => délai, 'retard' => jours de dépassement, 'depuis' => date]
 */
function wfRetard(array $dossier) {
    $delai = WF_DELAIS[$dossier['statut']] ?? null;
    if (!$delai) {
        return null;
    }
    $depuis = wfDepuisQuand($dossier);
    if (!$depuis) {
        return null;
    }
    $jours = wfJoursDepuis($depuis); // même calcul (MySQL) que le compteur du menu
    return $jours > $delai ? ['jours' => $jours, 'delai' => $delai, 'retard' => $jours - $delai, 'depuis' => $depuis] : null;
}

/** Table des relances envoyées (créée au premier usage, jamais pendant une transaction). */
function relancesInstallerTable() {
    global $pdo;
    static $fait = false;
    if ($fait || $pdo->query("SHOW TABLES LIKE 'relances_dossier'")->fetchColumn()) {
        $fait = true;
        return;
    }
    if ($pdo->inTransaction()) {
        throw new RuntimeException('Table des relances absente : création impossible pendant une transaction.');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS relances_dossier (
        id INT AUTO_INCREMENT PRIMARY KEY,
        dossier_id INT NOT NULL,
        statut VARCHAR(40) NOT NULL,
        etape_depuis DATETIME NOT NULL,
        type ENUM('relance','escalade') NOT NULL,
        numero INT NOT NULL DEFAULT 1,
        date_envoi DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_relance (dossier_id, statut, etape_depuis, type, numero),
        CONSTRAINT fk_relance_dossier FOREIGN KEY (dossier_id) REFERENCES dossiers(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $fait = true;
}

/**
 * Envoie les relances et escalades dues. Idempotent : une relance déjà envoyée
 * (même dossier, même étape, même numéro) ne l'est pas une seconde fois.
 * @return array ['relances' => n, 'escalades' => n]
 */
function relancesTraitement() {
    global $pdo;
    relancesInstallerTable();
    $bilan = ['relances' => 0, 'escalades' => 0];

    $place = implode(',', array_fill(0, count(WF_DELAIS), '?'));
    $stmt = $pdo->prepare("SELECT id, numero, nom_demandeur, statut, date_modification FROM dossiers WHERE statut IN ($place)");
    $stmt->execute(array_keys(WF_DELAIS));

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $dossier) {
        $retard = wfRetard($dossier);
        if (!$retard) {
            continue;
        }
        $etape_depuis = date('Y-m-d H:i:s', strtotime($retard['depuis']));
        $attentes = array_filter(wfQuiDoitAgir($dossier), function ($a) { return !empty($a['intervenant']); });

        // Relance n°1 au dépassement, puis un rappel par période de WF_RAPPEL_JOURS
        $numero = 1 + intdiv($retard['retard'], WF_RAPPEL_JOURS);
        if (relancesMarquer($dossier['id'], $dossier['statut'], $etape_depuis, 'relance', $numero)) {
            foreach ($attentes as $a) {
                relancesNotifier(wfUtilisateursIntervenant($a['intervenant'], $dossier['id']), $dossier,
                    ($numero === 1 ? 'Relance' : 'Rappel n°' . $numero) . ' — ' . $dossier['numero'],
                    'Le dossier ' . $dossier['numero'] . ' (' . $dossier['nom_demandeur'] . ') attend que vous puissiez '
                    . $a['quoi'] . ' depuis ' . $retard['jours'] . ' jours (délai indicatif : ' . $retard['delai'] . ' jours).');
            }
            $bilan['relances']++;
        }

        // Escalade au supérieur direct à deux fois le délai, une seule fois par étape
        if ($retard['jours'] >= 2 * $retard['delai'] && relancesMarquer($dossier['id'], $dossier['statut'], $etape_depuis, 'escalade', 1)) {
            foreach ($attentes as $a) {
                $superieur = WF_SUPERIEUR[$a['intervenant']] ?? null;
                if (!$superieur) {
                    continue;
                }
                relancesNotifier(wfUtilisateursIntervenant($superieur, $dossier['id']), $dossier,
                    'Dossier en retard — ' . $dossier['numero'],
                    'Le dossier ' . $dossier['numero'] . ' (' . $dossier['nom_demandeur'] . ') attend depuis ' . $retard['jours']
                    . ' jours que ' . $a['qui'] . ' puisse ' . $a['quoi'] . ' (délai indicatif : ' . $retard['delai'] . ' jours).');
            }
            $bilan['escalades']++;
        }
    }
    return $bilan;
}

/** Enregistre une relance ; renvoie false si elle avait déjà été envoyée. */
function relancesMarquer($dossier_id, $statut, $etape_depuis, $type, $numero) {
    global $pdo;
    $stmt = $pdo->prepare('INSERT IGNORE INTO relances_dossier (dossier_id, statut, etape_depuis, type, numero) VALUES (?, ?, ?, ?, ?)');
    $stmt->execute([$dossier_id, $statut, $etape_depuis, $type, $numero]);
    return $stmt->rowCount() === 1;
}

/** Notification in-app (et e-mail si activé) d'une relance. */
function relancesNotifier(array $user_ids, array $dossier, $titre, $message) {
    global $pdo;
    $user_ids = array_values(array_unique(array_filter(array_map('intval', $user_ids))));
    if (!$user_ids) {
        return;
    }
    try {
        $stmt = $pdo->prepare("INSERT INTO notifications (user_id, type, titre, message, dossier_id, lue, date_creation)
                               VALUES (?, 'relance', ?, ?, ?, 0, NOW())");
        foreach ($user_ids as $uid) {
            $stmt->execute([$uid, $titre, $message, $dossier['id']]);
        }
        if (!function_exists('sendEmail')) {
            require_once __DIR__ . '/email.php';
        }
        $place = implode(',', array_fill(0, count($user_ids), '?'));
        $stmt = $pdo->prepare("SELECT email FROM users WHERE id IN ($place) AND email IS NOT NULL AND email <> ''");
        $stmt->execute($user_ids);
        $corps = '<p>' . htmlspecialchars($message) . '</p><p><a href="'
               . htmlspecialchars(url('modules/dossiers/view.php?id=' . (int) $dossier['id'])) . '">Ouvrir le dossier</a></p>';
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $email) {
            sendEmail($email, 'SGDI - ' . $titre, $corps);
        }
    } catch (Exception $e) {
        error_log('Relance non envoyée : ' . $e->getMessage());
    }
}

/**
 * Déclenchement périodique (au plus toutes les 6 heures), depuis l'en-tête des pages.
 * Même principe que huitaineTraitementPeriodique() : verrou MySQL + date du dernier passage.
 */
function relancesTraitementPeriodique($intervalle_secondes = 21600) {
    global $pdo;
    if (!$pdo || $pdo->inTransaction()) {
        return;
    }
    try {
        if (!$pdo->query("SELECT GET_LOCK('sgdi_relances', 0)")->fetchColumn()) {
            return;
        }
        try {
            if (!$pdo->query("SHOW TABLES LIKE 'taches_planifiees'")->fetchColumn()) {
                return; // créée par le traitement des huitaines, exécuté juste avant
            }
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM taches_planifiees
                                   WHERE nom = 'relances' AND derniere_execution > NOW() - INTERVAL ? SECOND");
            $stmt->execute([(int) $intervalle_secondes]);
            if ($stmt->fetchColumn()) {
                return;
            }
            $pdo->exec("INSERT INTO taches_planifiees (nom, derniere_execution) VALUES ('relances', NOW())
                        ON DUPLICATE KEY UPDATE derniere_execution = NOW()");
            $bilan = relancesTraitement();
            $pdo->prepare("UPDATE taches_planifiees SET resultat = ? WHERE nom = 'relances'")
                ->execute([$bilan['relances'] . ' relance(s), ' . $bilan['escalades'] . ' escalade(s)']);
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('sgdi_relances')");
        }
    } catch (Exception $e) {
        error_log('Relances périodiques : ' . $e->getMessage());
    }
}

/** Nombre de dossiers en retard, en une seule requête (compteur du menu). Même règle que wfRetard(). */
function relancesNombreEnRetard() {
    global $pdo;
    $cas = '';
    $params = [];
    foreach (WF_DELAIS as $statut => $jours) {
        $cas .= ' WHEN ? THEN ' . (int) $jours;
        $params[] = $statut;
    }
    $place = implode(',', array_fill(0, count(WF_DELAIS), '?'));
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM dossiers d
            WHERE d.statut IN ($place)
              AND TIMESTAMPDIFF(DAY,
                    COALESCE((SELECT MAX(h.date_action) FROM historique h WHERE h.dossier_id = d.id AND h.nouveau_statut = d.statut),
                             d.date_modification),
                    NOW()) > CASE d.statut $cas END");
        $stmt->execute(array_merge(array_keys(WF_DELAIS), $params));
        return (int) $stmt->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

/**
 * Dossiers en retard, du plus en retard au moins en retard (page de suivi de la hiérarchie).
 * @return array lignes : dossier + retard + attentes
 */
function relancesDossiersEnRetard() {
    global $pdo;
    $place = implode(',', array_fill(0, count(WF_DELAIS), '?'));
    $stmt = $pdo->prepare("SELECT id, numero, nom_demandeur, type_infrastructure, sous_type, ville, statut, date_modification
                           FROM dossiers WHERE statut IN ($place)");
    $stmt->execute(array_keys(WF_DELAIS));
    $liste = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $d) {
        if ($retard = wfRetard($d)) {
            $liste[] = $d + ['retard' => $retard, 'attentes' => wfQuiDoitAgir($d)];
        }
    }
    usort($liste, function ($a, $b) { return $b['retard']['retard'] <=> $a['retard']['retard']; });
    return $liste;
}
