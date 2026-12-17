/**
 * Service Worker pour SGDI
 * Permet le fonctionnement offline et améliore les performances
 */

const CACHE_NAME = 'sgdi-v2';

// Chemins relatifs à l'emplacement du service worker :
// fonctionne à la racine (Railway) comme en sous-dossier (WAMP /dppg-implantation/)
const BASE = new URL('./', self.location).pathname;
const OFFLINE_URL = BASE + 'offline.html';
const CACHE_URLS = [
    OFFLINE_URL,
    BASE + 'manifest.json'
];

// Page de secours si même offline.html n'est pas disponible
function offlineFallback() {
    return new Response(
        '<!DOCTYPE html><html lang="fr"><meta charset="UTF-8"><title>SGDI - hors ligne</title>' +
        '<body style="font-family:sans-serif;text-align:center;padding:3rem">' +
        '<h1>Serveur injoignable</h1><p>Le serveur SGDI ne répond pas pour le moment.</p>' +
        '<button onclick="location.reload()">Réessayer</button></body></html>',
        { status: 503, headers: { 'Content-Type': 'text/html; charset=UTF-8' } }
    );
}

/**
 * Installation du Service Worker
 */
self.addEventListener('install', (event) => {
    console.log('[SW] Installation en cours...');

    event.waitUntil(
        caches.open(CACHE_NAME)
            .then((cache) => {
                console.log('[SW] Cache ouvert');
                return Promise.all(CACHE_URLS.map((u) =>
                    cache.add(u).catch((err) => console.warn('[SW] Non mis en cache:', u, err))
                ));
            })
            .then(() => {
                console.log('[SW] Fichiers mis en cache');
                return self.skipWaiting();
            })
            .catch((error) => {
                console.error('[SW] Erreur lors de la mise en cache:', error);
            })
    );
});

/**
 * Activation du Service Worker
 */
self.addEventListener('activate', (event) => {
    console.log('[SW] Activation en cours...');

    event.waitUntil(
        caches.keys()
            .then((cacheNames) => {
                return Promise.all(
                    cacheNames
                        .filter((cacheName) => {
                            // Supprimer les anciens caches
                            return cacheName !== CACHE_NAME;
                        })
                        .map((cacheName) => {
                            console.log('[SW] Suppression du cache:', cacheName);
                            return caches.delete(cacheName);
                        })
                );
            })
            .then(() => {
                console.log('[SW] Service Worker activé');
                return self.clients.claim();
            })
    );
});

/**
 * Interception des requêtes
 * Stratégie: Network First, puis Cache
 */
self.addEventListener('fetch', (event) => {
    const { request } = event;

    // Ignorer les requêtes non-GET
    if (request.method !== 'GET') {
        return;
    }

    // Domaines externes (CDN) : laissés au cache HTTP du navigateur
    const url = new URL(request.url);
    if (url.origin !== location.origin) {
        return;
    }

    // Fichiers statiques locaux (CSS, JS, images) : cache d'abord.
    // Leurs URL sont versionnées (?v=date de modification), donc un fichier
    // modifié a une nouvelle URL et sera téléchargé à nouveau.
    if (url.pathname.includes('/assets/') && !url.pathname.includes('/assets/uploads/')) {
        event.respondWith(
            caches.open(CACHE_NAME).then((cache) =>
                cache.match(request).then((cached) => {
                    if (cached) {
                        return cached;
                    }
                    return fetch(request).then((response) => {
                        if (response && response.status === 200) {
                            // Retirer les anciennes versions du même fichier
                            cache.keys().then((keys) => keys
                                .filter((key) => new URL(key.url).pathname === url.pathname && key.url !== request.url)
                                .forEach((key) => cache.delete(key)));
                            cache.put(request, response.clone());
                        }
                        return response;
                    });
                })
            )
        );
        return;
    }

    // Pages et autres requêtes : réseau uniquement.
    // Les pages HTML ne sont jamais mises en cache : elles contiennent des
    // données personnelles et ne doivent pas survivre à la déconnexion.
    if (request.mode === 'navigate') {
        // Serveur injoignable : page hors ligne au lieu d'une erreur ERR_FAILED
        event.respondWith(
            fetch(request).catch(() =>
                caches.match(OFFLINE_URL).then((cached) => cached || offlineFallback())
            )
        );
    }
    // Autres requêtes (AJAX, téléchargements) : non interceptées
});

/**
 * Synchronisation en arrière-plan
 */
self.addEventListener('sync', (event) => {
    console.log('[SW] Synchronisation:', event.tag);

    if (event.tag === 'sync-dossiers') {
        event.waitUntil(syncDossiers());
    }
});

/**
 * Notifications push
 */
self.addEventListener('push', (event) => {
    const options = {
        body: event.data ? event.data.text() : 'Nouvelle notification SGDI',
        icon: BASE + 'assets/images/icons/icon-192x192.png',
        badge: BASE + 'assets/images/icons/icon-72x72.png',
        vibrate: [200, 100, 200],
        tag: 'sgdi-notification',
        actions: [
            {
                action: 'open',
                title: 'Ouvrir',
                icon: BASE + 'assets/images/icons/icon-96x96.png'
            },
            {
                action: 'close',
                title: 'Fermer',
                icon: BASE + 'assets/images/icons/icon-96x96.png'
            }
        ]
    };

    event.waitUntil(
        self.registration.showNotification('SGDI', options)
    );
});

/**
 * Clic sur notification
 */
self.addEventListener('notificationclick', (event) => {
    event.notification.close();

    if (event.action === 'open') {
        event.waitUntil(
            clients.openWindow(BASE)
        );
    }
});

/**
 * Fonction de synchronisation des dossiers
 */
async function syncDossiers() {
    try {
        // Récupérer les données en attente depuis IndexedDB
        const db = await openDatabase();
        const pendingData = await getPendingSync(db);

        if (pendingData.length === 0) {
            console.log('[SW] Aucune donnée en attente de synchronisation');
            return;
        }

        // Envoyer les données au serveur
        for (const data of pendingData) {
            try {
                const response = await fetch(BASE + 'api/sync', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify(data)
                });

                if (response.ok) {
                    await removePendingSync(db, data.id);
                    console.log('[SW] Synchronisation réussie:', data.id);
                }
            } catch (error) {
                console.error('[SW] Erreur de synchronisation:', error);
            }
        }
    } catch (error) {
        console.error('[SW] Erreur lors de la synchronisation:', error);
    }
}

/**
 * Ouvrir IndexedDB
 */
function openDatabase() {
    return new Promise((resolve, reject) => {
        const request = indexedDB.open('SGDI_DB', 1);

        request.onerror = () => reject(request.error);
        request.onsuccess = () => resolve(request.result);

        request.onupgradeneeded = (event) => {
            const db = event.target.result;
            if (!db.objectStoreNames.contains('pending_sync')) {
                db.createObjectStore('pending_sync', { keyPath: 'id', autoIncrement: true });
            }
        };
    });
}

/**
 * Récupérer les données en attente
 */
function getPendingSync(db) {
    return new Promise((resolve, reject) => {
        const transaction = db.transaction(['pending_sync'], 'readonly');
        const store = transaction.objectStore('pending_sync');
        const request = store.getAll();

        request.onerror = () => reject(request.error);
        request.onsuccess = () => resolve(request.result);
    });
}

/**
 * Supprimer une donnée synchronisée
 */
function removePendingSync(db, id) {
    return new Promise((resolve, reject) => {
        const transaction = db.transaction(['pending_sync'], 'readwrite');
        const store = transaction.objectStore('pending_sync');
        const request = store.delete(id);

        request.onerror = () => reject(request.error);
        request.onsuccess = () => resolve();
    });
}

/**
 * Messages du client
 */
self.addEventListener('message', (event) => {
    console.log('[SW] Message reçu:', event.data);

    if (event.data && event.data.type === 'SKIP_WAITING') {
        self.skipWaiting();
    }

    if (event.data && event.data.type === 'CLEAR_CACHE') {
        event.waitUntil(
            caches.keys().then((cacheNames) => {
                return Promise.all(
                    cacheNames.map((cacheName) => caches.delete(cacheName))
                );
            })
        );
    }
});

console.log('[SW] Service Worker chargé');
