<?php
/**
 * Validation des positions sur image satellite
 *
 * File de travail : une station historique à la fois, affichée sur l'image satellite avec les stations
 * OpenStreetMap et les dossiers déjà placés alentour. On confirme la position, on déplace le repère sur
 * l'auvent de la station, ou on la déclare introuvable (relevé terrain). Indépendant de la couverture OSM.
 */
require_once '../../includes/auth.php';
require_once '../../includes/ui.php';
require_once '../../includes/geoloc_historique.php';

requireLogin();
if (!hasAnyRole(['admin', 'chef_service'])) {
    redirect(url('dashboard.php'), 'Accès réservé à l\'administrateur et au Chef de Service', 'error');
}

$categories = geolocCategoriesSatellite();
$filtres = [
    'categorie' => isset($categories[$_GET['categorie'] ?? '']) ? $_GET['categorie'] : 'a_verifier',
    'region' => trim($_GET['region'] ?? ''),
    'marque' => trim($_GET['marque'] ?? ''),
];
$url_file = function (array $f = []) use ($filtres) {
    return url('modules/admin_gps/satellite.php?' . http_build_query(array_filter(array_merge($filtres, $f), 'strlen')));
};

// Dossiers passés pendant la session (revus plus tard)
$_SESSION['satellite_passes'] = $_SESSION['satellite_passes'] ?? [];
$passes = &$_SESSION['satellite_passes'];

// ---------- Actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    exigerCSRF($url_file());
    $id = (int) ($_POST['dossier_id'] ?? 0);
    $action = $_POST['action'] ?? '';

    if ($action === 'valider') {
        list($ok, $message) = geolocValiderSatellite($id, $_POST['lat'] ?? '', $_POST['lon'] ?? '', $_SESSION['user_id']);
        if (!$ok) redirect($url_file(['id' => $id]), $message, 'error');
        redirect($url_file(), $message, 'success');
    }
    if ($action === 'introuvable') {
        $numero = geolocIntrouvableSurImage($id, $_SESSION['user_id'], trim(mb_substr($_POST['remarque'] ?? '', 0, 250)));
        redirect($url_file(), $numero ? 'Dossier ' . $numero . ' : à relever sur le terrain.' : 'Action impossible sur ce dossier.', $numero ? 'info' : 'error');
    }
    if ($action === 'passer') {
        $passes[$id] = true;
        redirect($url_file());
    }
    if ($action === 'reprendre_passes') {
        $passes = [];
        redirect($url_file(), 'Les dossiers passés sont de nouveau dans la file.', 'info');
    }
    redirect($url_file());
}

// ---------- Données ----------
$file = geolocFileSatellite($filtres);
$restants = array_values(array_filter($file['dossiers'], function ($d) use ($passes) { return empty($passes[$d['id']]); }));
$nb_passes = count($file['dossiers']) - count($restants);

// Dossier demandé explicitement (retour après erreur), sinon le premier de la file
$dossier = null;
if (isset($_GET['id'])) {
    foreach ($file['dossiers'] as $d) if ((int) $d['id'] === (int) $_GET['id']) $dossier = $d;
}
$dossier = $dossier ?: ($restants[0] ?? null);
$contexte = $dossier ? geolocContexteSatellite($dossier) : null;
$rang = $dossier ? array_search($dossier['id'], array_column($restants, 'id')) : false;

$regions = $pdo->query("SELECT DISTINCT region FROM dossiers WHERE est_historique = 1 AND region <> '' ORDER BY region")->fetchAll(PDO::FETCH_COLUMN);
$marques = $pdo->query("SELECT nom_demandeur, COUNT(*) n FROM dossiers WHERE est_historique = 1 GROUP BY nom_demandeur ORDER BY n DESC, nom_demandeur")->fetchAll();

$couverture = $pdo->query('SELECT COUNT(*) FROM dossiers WHERE est_historique = 1')->fetchColumn();
$avancement = $couverture ? round($file['validees'] / $couverture * 100) : 0;

$page_title = 'Validation sur image satellite';
$extra_head = '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css">';
require_once '../../includes/header.php';

echo uiPageHeader(
    'Validation sur image satellite',
    'Placez chaque station historique sur son emplacement réel. Une position validée ici n\'est plus jamais modifiée automatiquement.',
    [['label' => 'Tableau de bord', 'url' => url('dashboard.php')], ['label' => 'Gestion GPS', 'url' => url('modules/admin_gps/index.php')], ['label' => 'Image satellite']],
    '<a class="btn btn-ghost" href="' . url('modules/admin_gps/index.php') . '"><i class="fas fa-arrow-left"></i> Gestion GPS</a>'
);
?>

<style>
    .sat-layout { display: grid; grid-template-columns: minmax(0, 340px) minmax(0, 1fr); gap: 1rem; align-items: start; }
    .sat-carte { height: calc(100vh - 15rem); min-height: 480px; border-radius: var(--radius, 8px); }
    .sat-panneau .card-body > * + * { margin-top: .9rem; }
    .sat-panneau dl { display: grid; grid-template-columns: auto 1fr; gap: .2rem .75rem; margin: 0; font-size: .9rem; }
    .sat-panneau dt { font-weight: 500; color: var(--sgdi-text-muted, #6c757d); }
    .sat-panneau dd { margin: 0; overflow-wrap: anywhere; }
    .sat-deplacement { font-size: .85rem; }
    .sat-legende { display: flex; flex-wrap: wrap; gap: .35rem .9rem; font-size: .8rem; }
    .sat-legende span::before { content: ''; display: inline-block; width: .7rem; height: .7rem; border-radius: 50%; margin-right: .3rem; vertical-align: -1px; background: var(--c); border: 2px solid #fff; box-shadow: 0 0 0 1px rgba(0,0,0,.35); }
    .sat-legende .l-repere { --c: #e53935; } .sat-legende .l-meme { --c: #2e7d32; } .sat-legende .l-sans { --c: #1e88e5; }
    .sat-legende .l-autre { --c: #fb8c00; } .sat-legende .l-dossier::before { border-radius: 2px; --c: #8e24aa; }
    .sat-touches kbd { font-size: .75rem; }
    .sat-filtres { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
    .sat-filtres .form-select { width: auto; max-width: 100%; }
    .leaflet-tooltip.sat-etiquette { font-size: .78rem; }
    @media (max-width: 991.98px) {
        .sat-layout { grid-template-columns: minmax(0, 1fr); }
        .sat-carte { height: 60vh; min-height: 360px; }
    }
</style>

<div class="row row-cols-2 row-cols-lg-5 g-3 mb-3">
    <div class="col"><?php echo uiKpiCard('Validées sur image', $file['validees'] . ' / ' . $couverture, 'fa-satellite', 'succes', $avancement . ' % des stations historiques'); ?></div>
    <?php foreach (['a_verifier' => ['fa-circle-question', 'paiement'], 'approx' => ['fa-location-crosshairs', 'preparation'], 'sans' => ['fa-location-pin-lock', 'danger'], 'introuvables' => ['fa-person-hiking', 'instruction']] as $code => $o): ?>
    <div class="col"><?php echo uiKpiCard($categories[$code][0], $file['compteurs'][$code], $o[0], $o[1], $categories[$code][1], $url_file(['categorie' => $code])); ?></div>
    <?php endforeach; ?>
</div>

<form method="get" class="card mb-3">
    <div class="toolbar sat-filtres">
        <label class="visually-hidden" for="f-categorie">Catégorie</label>
        <select class="form-select form-select-sm" id="f-categorie" name="categorie" onchange="this.form.submit()">
            <?php foreach ($categories as $code => $c): ?>
            <option value="<?php echo $code; ?>" <?php echo $filtres['categorie'] === $code ? 'selected' : ''; ?>><?php echo sanitize($c[0]); ?> (<?php echo $file['compteurs'][$code]; ?>)</option>
            <?php endforeach; ?>
        </select>
        <label class="visually-hidden" for="f-region">Région</label>
        <select class="form-select form-select-sm" id="f-region" name="region" onchange="this.form.submit()">
            <option value="">Toutes les régions</option>
            <?php foreach ($regions as $r): ?><option <?php echo $filtres['region'] === $r ? 'selected' : ''; ?>><?php echo sanitize($r); ?></option><?php endforeach; ?>
        </select>
        <label class="visually-hidden" for="f-marque">Marque</label>
        <select class="form-select form-select-sm" id="f-marque" name="marque" onchange="this.form.submit()">
            <option value="">Toutes les marques</option>
            <?php foreach ($marques as $m): ?><option value="<?php echo sanitize($m['nom_demandeur']); ?>" <?php echo $filtres['marque'] === $m['nom_demandeur'] ? 'selected' : ''; ?>><?php echo sanitize($m['nom_demandeur']); ?> (<?php echo (int) $m['n']; ?>)</option><?php endforeach; ?>
        </select>
        <noscript><button class="btn btn-sm btn-primary">Filtrer</button></noscript>
        <span class="small text-muted-sgdi ms-auto">
            <?php echo count($restants); ?> dans la file<?php if ($nb_passes): ?> · <?php echo $nb_passes; ?> passé(s)<?php endif; ?>
        </span>
    </div>
</form>

<?php if ($nb_passes && !$restants): ?>
<form method="post" class="mb-3"><?php echo csrfField(); ?><input type="hidden" name="action" value="reprendre_passes">
    <button class="btn btn-outline-secondary"><i class="fas fa-rotate-left"></i> Reprendre les <?php echo $nb_passes; ?> dossier(s) passé(s)</button></form>
<?php endif; ?>

<?php if (!$dossier): ?>
    <div class="card"><?php echo uiEmptyState('Rien à traiter dans cette catégorie', 'Changez de catégorie ou de filtre pour continuer.', 'fa-circle-check'); ?></div>
<?php else:
    $c = $contexte;
    $depart = $c['depart'];
    $lieu = implode(', ', array_filter([$dossier['lieu_dit'], $dossier['quartier'], $dossier['ville']]));
    $admin = implode(' · ', array_filter([$dossier['arrondissement'], $dossier['departement'], $dossier['region']])); ?>

<div class="sat-layout">
    <div class="card sat-panneau">
        <div class="card-body">
            <div>
                <div class="small text-muted-sgdi">
                    <?php echo $rang !== false ? 'Dossier ' . ($rang + 1) . ' sur ' . count($restants) : 'Dossier demandé'; ?> · <?php echo sanitize($categories[$file['categorie']][0]); ?>
                </div>
                <h2 class="h5 mb-0"><?php echo sanitize($dossier['nom_demandeur']); ?></h2>
                <span class="mono small">N° <?php echo sanitize($dossier['numero']); ?></span>
            </div>
            <dl>
                <dt>Lieu</dt><dd><?php echo sanitize($lieu ?: '—'); ?></dd>
                <dt>Zone</dt><dd><?php echo sanitize($admin ?: '—'); ?></dd>
                <dt>Position</dt><dd><?php echo $dossier['coordonnees_gps'] ? sanitize($dossier['source_gps'] ?: 'Source inconnue') : 'Aucune'; ?></dd>
                <?php if (!empty($c['station_actuelle'])): ?>
                <dt>Point OSM</dt><dd>« <?php echo sanitize($c['station_actuelle']['nom']); ?> » <span class="text-muted-sgdi">(saisi par un contributeur OpenStreetMap, parfois décalé de quelques dizaines de mètres)</span></dd>
                <?php endif; ?>
            </dl>

            <?php if (!$depart): ?>
            <div class="alert alert-warning small mb-0">Localité introuvable dans OpenStreetMap : naviguez jusqu'au lieu sur la carte, puis cliquez sur la station.</div>
            <?php elseif ($depart['origine'] === 'localite'): ?>
            <div class="alert alert-info small mb-0">Carte centrée sur <?php echo sanitize($depart['nom']); ?>. Cherchez la station et cliquez dessus.</div>
            <?php endif; ?>

            <form method="post" id="form-valider">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="valider">
                <input type="hidden" name="dossier_id" value="<?php echo (int) $dossier['id']; ?>">
                <input type="hidden" name="lat" id="champ-lat" value="<?php echo $depart ? $depart['lat'] : ''; ?>">
                <input type="hidden" name="lon" id="champ-lon" value="<?php echo $depart ? $depart['lon'] : ''; ?>">
                <p class="sat-deplacement mb-2" id="deplacement" aria-live="polite">
                    <?php echo $depart && $depart['origine'] === 'position' ? 'Repère sur la position actuelle.' : 'Cliquez sur la station pour placer le repère.'; ?>
                </p>
                <button type="submit" class="btn btn-primary w-100" id="btn-valider" <?php echo $depart && $depart['origine'] === 'position' ? '' : 'disabled'; ?>>
                    <i class="fas fa-check"></i> <span id="libelle-valider"><?php echo $depart && $depart['origine'] === 'position' ? 'Confirmer cette position' : 'Enregistrer la position'; ?></span>
                </button>
            </form>

            <div class="d-flex gap-2">
                <form method="post" class="flex-fill" id="form-passer">
                    <?php echo csrfField(); ?><input type="hidden" name="action" value="passer"><input type="hidden" name="dossier_id" value="<?php echo (int) $dossier['id']; ?>">
                    <button class="btn btn-outline-secondary w-100"><i class="fas fa-forward"></i> Passer</button>
                </form>
                <button type="button" class="btn btn-outline-danger flex-fill" data-bs-toggle="collapse" data-bs-target="#bloc-introuvable" aria-expanded="false" aria-controls="bloc-introuvable">
                    <i class="fas fa-eye-slash"></i> Introuvable
                </button>
            </div>
            <form method="post" class="collapse" id="bloc-introuvable">
                <?php echo csrfField(); ?><input type="hidden" name="action" value="introuvable"><input type="hidden" name="dossier_id" value="<?php echo (int) $dossier['id']; ?>">
                <label class="form-label small" for="remarque">Remarque (facultatif)</label>
                <input class="form-control form-control-sm mb-2" id="remarque" name="remarque" maxlength="250" placeholder="Ex. : deux stations possibles, image trop floue">
                <button class="btn btn-sm btn-danger w-100">Station introuvable sur l'image : relevé terrain</button>
            </form>

            <form id="form-lieu" class="d-flex gap-2" role="search">
                <label class="visually-hidden" for="champ-lieu">Aller à un lieu</label>
                <input class="form-control form-control-sm" id="champ-lieu" placeholder="Aller à un lieu (ville, quartier…)" value="<?php echo sanitize($dossier['coordonnees_gps'] ? '' : implode(', ', array_filter([$dossier['quartier'], $dossier['ville']]))); ?>">
                <button class="btn btn-sm btn-outline-secondary" aria-label="Chercher"><i class="fas fa-magnifying-glass"></i></button>
            </form>
            <div id="resultats-lieu" class="list-group list-group-flush small" aria-live="polite"></div>

            <div class="sat-legende" aria-label="Légende">
                <span class="l-repere">Repère</span><span class="l-meme">OSM même marque</span><span class="l-sans">OSM sans nom</span>
                <span class="l-autre">OSM autre marque</span><span class="l-dossier">Autre dossier placé</span>
            </div>
            <div class="small text-muted-sgdi sat-touches">
                Clic sur la carte : déplacer le repère · <kbd>Entrée</kbd> valider · <kbd>P</kbd> passer · <kbd>R</kbd> recentrer
            </div>
            <div class="d-flex flex-wrap gap-2 small">
                <a href="<?php echo url('modules/dossiers/view.php?id=' . (int) $dossier['id']); ?>" target="_blank" rel="noopener"><i class="fas fa-folder-open"></i> Fiche du dossier</a>
                <a href="#" id="lien-google" target="_blank" rel="noopener"><i class="fas fa-up-right-from-square"></i> Repère sur Google Maps</a>
                <a href="https://www.google.com/maps/search/?api=1&amp;query=<?php echo rawurlencode('station ' . $dossier['nom_demandeur'] . ' ' . $dossier['ville'] . ' Cameroun'); ?>" target="_blank" rel="noopener"><i class="fas fa-magnifying-glass"></i> Chercher « <?php echo sanitize($dossier['nom_demandeur'] . ' ' . $dossier['ville']); ?> » sur Google Maps</a>
                <a href="#" id="lien-osm" target="_blank" rel="noopener"><i class="fas fa-up-right-from-square"></i> OpenStreetMap</a>
            </div>
        </div>
    </div>

    <div class="card">
        <div id="carte" class="sat-carte" role="region" aria-label="Image satellite autour de la station"></div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>
<script>
(function () {
    'use strict';
    var DEPART = <?php echo json_encode($depart); ?>;
    var STATIONS = <?php echo json_encode($c['stations'], JSON_UNESCAPED_UNICODE); ?>;
    var DOSSIERS = <?php echo json_encode($c['dossiers'], JSON_UNESCAPED_UNICODE); ?>;
    var COULEURS = { meme: '#2e7d32', sans_nom: '#1e88e5', autre: '#fb8c00' };
    var esc = window.sgdiEsc || function (s) { return String(s).replace(/[&<>"']/g, function (x) { return '&#' + x.charCodeAt(0) + ';'; }); };

    var esri = 'https://server.arcgisonline.com/ArcGIS/rest/services/';
    var satellite = L.tileLayer(esri + 'World_Imagery/MapServer/tile/{z}/{y}/{x}', { maxNativeZoom: 19, maxZoom: 20, attribution: 'Imagerie © Esri, Maxar, Earthstar Geographics' });
    var plan = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxNativeZoom: 19, maxZoom: 20, attribution: '© contributeurs OpenStreetMap' });
    var noms = L.tileLayer(esri + 'Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}', { maxNativeZoom: 19, maxZoom: 20 });
    var routes = L.tileLayer(esri + 'Reference/World_Transportation/MapServer/tile/{z}/{y}/{x}', { maxNativeZoom: 19, maxZoom: 20 });

    var carte = L.map('carte', { layers: [satellite, routes, noms], zoomSnap: .5 });
    L.control.layers({ 'Image satellite': satellite, 'Plan OpenStreetMap': plan }, { 'Routes': routes, 'Noms de lieux': noms }).addTo(carte);
    L.control.scale({ imperial: false }).addTo(carte);

    var zoomDepart = DEPART ? (DEPART.origine === 'position' ? 18 : 15) : 6;
    var centre = DEPART ? [DEPART.lat, DEPART.lon] : [7.37, 12.35];
    carte.setView(centre, zoomDepart);

    // Stations OpenStreetMap et dossiers déjà placés
    STATIONS.forEach(function (s) {
        var m = L.circleMarker([s.lat, s.lon], { radius: 8, color: '#fff', weight: 2, fillColor: COULEURS[s.accord], fillOpacity: s.occupee ? .35 : .95 }).addTo(carte);
        m.bindTooltip('<strong>' + esc(s.nom) + '</strong><br>' + esc(s.marque) + (s.occupee ? '<br><em>Déjà attribuée : ' + esc(s.occupee) + '</em>' : '<br>Cliquer pour y placer le repère'), { className: 'sat-etiquette' });
        m.on('click', function (e) { L.DomEvent.stopPropagation(e); placer(L.latLng(s.lat, s.lon)); });
    });
    DOSSIERS.forEach(function (d) {
        L.marker([d.lat, d.lon], { interactive: true, keyboard: false, icon: L.divIcon({ className: '', iconSize: [12, 12],
            html: '<span style="display:block;width:12px;height:12px;background:#8e24aa;border:2px solid #fff;border-radius:2px;box-shadow:0 0 0 1px rgba(0,0,0,.4)"></span>' }) })
            .bindTooltip(esc(d.nom) + '<br>N° ' + esc(d.numero) + (d.verifie ? ' · vérifié' : ''), { className: 'sat-etiquette' }).addTo(carte);
    });

    // Repère déplaçable : la position qui sera enregistrée
    var repere = null;
    var champLat = document.getElementById('champ-lat'), champLon = document.getElementById('champ-lon');
    var btn = document.getElementById('btn-valider'), libelle = document.getElementById('libelle-valider'), info = document.getElementById('deplacement');
    function iconeRepere() {
        return L.divIcon({ className: '', iconSize: [28, 40], iconAnchor: [14, 39],
            html: '<svg width="28" height="40" viewBox="0 0 28 40" aria-hidden="true"><path d="M14 39C14 39 27 23.5 27 13.5A13 13 0 0 0 1 13.5C1 23.5 14 39 14 39Z" fill="#e53935" stroke="#fff" stroke-width="2"/><circle cx="14" cy="13.5" r="4.5" fill="#fff"/></svg>' });
    }
    function majLiens(p) {
        document.getElementById('lien-google').href = 'https://www.google.com/maps/search/?api=1&query=' + p.lat.toFixed(6) + '%2C' + p.lng.toFixed(6);
        document.getElementById('lien-osm').href = 'https://www.openstreetmap.org/?mlat=' + p.lat.toFixed(6) + '&mlon=' + p.lng.toFixed(6) + '#map=19/' + p.lat.toFixed(6) + '/' + p.lng.toFixed(6);
    }
    function placer(p) {
        if (!repere) {
            repere = L.marker(p, { draggable: true, icon: iconeRepere(), zIndexOffset: 1000, title: 'Repère à enregistrer', keyboard: false }).addTo(carte);
            repere.on('dragend', function () { maj(repere.getLatLng()); });
        } else {
            repere.setLatLng(p);
        }
        maj(p);
    }
    function maj(p) {
        champLat.value = p.lat.toFixed(6);
        champLon.value = p.lng.toFixed(6);
        btn.disabled = false;
        majLiens(p);
        if (DEPART && DEPART.origine === 'position') {
            var d = Math.round(carte.distance([DEPART.lat, DEPART.lon], p));
            libelle.textContent = d < 3 ? 'Confirmer cette position' : 'Enregistrer la nouvelle position';
            info.textContent = d < 3 ? 'Repère sur la position actuelle.' : 'Repère déplacé de ' + (d < 1000 ? d + ' m' : (d / 1000).toFixed(1).replace('.', ',') + ' km') + ' par rapport à la position actuelle.';
        } else {
            libelle.textContent = 'Enregistrer la position';
            info.textContent = 'Repère placé. Zoomez pour vérifier qu\'il est bien sur l\'auvent de la station.';
        }
    }
    if (DEPART && DEPART.origine === 'position') placer(L.latLng(DEPART.lat, DEPART.lon));
    else majLiens(carte.getCenter());
    carte.on('click', function (e) { placer(e.latlng); });

    document.getElementById('form-valider').addEventListener('submit', function (e) {
        if (!champLat.value || btn.disabled) { e.preventDefault(); return; }
        btn.disabled = true;
    });

    // Recherche de lieu (OpenStreetMap / Nominatim), limitée au Cameroun
    var REGION = <?php echo json_encode((string) $dossier['region'], JSON_UNESCAPED_UNICODE); ?>;
    var resultats = document.getElementById('resultats-lieu');
    document.getElementById('form-lieu').addEventListener('submit', function (e) {
        e.preventDefault();
        var q = document.getElementById('champ-lieu').value.trim();
        if (!q) return;
        resultats.innerHTML = '<div class="list-group-item text-muted-sgdi">Recherche…</div>';
        var chercher = function (texte) {
            return fetch('https://nominatim.openstreetmap.org/search?format=jsonv2&countrycodes=cm&limit=6&accept-language=fr&q=' + encodeURIComponent(texte))
                .then(function (r) { return r.json(); });
        };
        chercher(REGION ? q + ', ' + REGION.replace(/_/g, '-') : q)
            .then(function (l) { return l.length ? l : chercher(q); })
            .then(function (lieux) {
                if (!lieux.length) { resultats.innerHTML = '<div class="list-group-item text-muted-sgdi">Aucun lieu trouvé.</div>'; return; }
                resultats.innerHTML = '';
                lieux.forEach(function (l) {
                    var b = document.createElement('button');
                    b.type = 'button';
                    b.className = 'list-group-item list-group-item-action';
                    b.textContent = l.display_name.replace(/, Cameroun$/, '');
                    b.addEventListener('click', function () { carte.setView([+l.lat, +l.lon], 16); resultats.innerHTML = ''; });
                    resultats.appendChild(b);
                });
            })
            .catch(function () { resultats.innerHTML = '<div class="list-group-item text-danger">Recherche impossible (connexion internet ?).</div>'; });
    });

    // Raccourcis clavier (hors champs de saisie)
    document.addEventListener('keydown', function (e) {
        if (e.ctrlKey || e.metaKey || e.altKey || /INPUT|TEXTAREA|SELECT|BUTTON/.test(e.target.tagName)) return;
        if (e.key === 'Enter' && !btn.disabled) { e.preventDefault(); document.getElementById('form-valider').requestSubmit(); }
        else if (e.key === 'p' || e.key === 'P') { e.preventDefault(); document.getElementById('form-passer').requestSubmit(); }
        else if (e.key === 'r' || e.key === 'R') { e.preventDefault(); carte.setView(repere ? repere.getLatLng() : centre, zoomDepart); }
    });
})();
</script>
<?php endif; ?>

<?php require_once '../../includes/footer.php'; ?>
