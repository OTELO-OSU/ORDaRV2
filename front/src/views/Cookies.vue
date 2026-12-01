<template>
    <v-container fluid class="py-6 py-sm-8 px-2 px-sm-4">
        <v-card-title class="text-h5 text-sm-h4 text-center d-flex align-center justify-center flex-wrap px-2">
            <v-icon class="me-2">mdi-cookie</v-icon>
            <b>{{ lang === 'fr' ? 'Cookies et autres traceurs' : 'Cookies and other trackers' }}</b>
        </v-card-title>
        <div class="d-flex justify-center mb-4" role="group" :aria-label="lang === 'fr' ? 'Langue' : 'Language'">
            <v-btn :variant="lang === 'fr' ? 'flat' : 'outlined'" @click="lang = 'fr'">Français</v-btn>
            <v-btn class="ms-2" :variant="lang === 'en' ? 'flat' : 'outlined'" @click="lang = 'en'">English</v-btn>
        </div>
        <v-card flat class="mx-auto" max-width="900">
            <v-card-text v-if="lang === 'fr'">
                <p>ORDaR utilise des cookies et des éléments de stockage local ou de session pour l’authentification, les préférences et certaines fonctions du service. Un bandeau vous demande votre consentement aux cookies. Le bouton de révocation ci-dessous met à jour le choix enregistré, mais ne supprime pas les autres données déjà stockées dans votre navigateur.</p>
                <v-table density="compact" class="my-4">
                    <thead><tr><th>Traceur</th><th>Type</th><th>Finalité</th><th>Durée constatée</th></tr></thead>
                    <tbody>
                        <tr v-for="row in trackers.fr" :key="row.name"><td><code>{{ row.name }}</code></td><td>{{ row.type }}</td><td>{{ row.purpose }}</td><td>{{ row.lifetime }}</td></tr>
                    </tbody>
                </v-table>
                <p>Les cartes affichées sur les fiches des jeux de données sont chargées depuis OpenFreeMap ; ce service reçoit l’adresse IP du navigateur lors du chargement. Le bouton de partage LinkedIn est un simple lien.</p>
                <p>L’identifiant utilisé pour les statistiques ne possède pas de date d’expiration automatique. Les identifiants associés aux consultations et téléchargements sont également conservés dans les statistiques du serveur sans purge automatique configurée. Vous pouvez effacer les données de stockage local depuis les réglages de votre navigateur ; le blocage des cookies peut empêcher la connexion à votre compte.</p>
                <p>Vous pouvez révoquer votre consentement à l’aide du bouton ci-dessous. Cette action ne supprime pas les autres données enregistrées dans votre navigateur.</p>
                <p>Pour en savoir plus sur le traitement de vos données, consultez la page <router-link to="/terms">Mentions légales et données personnelles</router-link>.</p>
            </v-card-text>
            <v-card-text v-else>
                <p>ORDaR uses cookies and local or session storage for authentication, preferences and some service features. A banner asks you to consent to cookies. The revoke button below updates the saved choice but does not delete other data already stored in your browser.</p>
                <v-table density="compact" class="my-4">
                    <thead><tr><th>Tracker</th><th>Type</th><th>Purpose</th><th>Observed lifetime</th></tr></thead>
                    <tbody>
                        <tr v-for="row in trackers.en" :key="row.name"><td><code>{{ row.name }}</code></td><td>{{ row.type }}</td><td>{{ row.purpose }}</td><td>{{ row.lifetime }}</td></tr>
                    </tbody>
                </v-table>
                <p>Maps on dataset pages are loaded from OpenFreeMap; this service receives the browser’s IP address when they load. The LinkedIn share button is a simple link.</p>
                <p>The identifier used for statistics has no automatic expiry date. Identifiers associated with views and downloads are also retained in server statistics without an automatic purge configured. You can clear browser storage using your browser settings; blocking cookies may prevent you from signing in.</p>
                <p>You can revoke your consent using the button below. This action does not delete other data stored in your browser.</p>
                <p>For more about how your data is processed, see the <router-link to="/terms">Legal notice and personal data</router-link> page.</p>
            </v-card-text>
            <v-card-actions class="pa-4">
                <v-btn color="error" @click="revokeCookies">
                    {{ lang === 'fr' ? 'Révoquer le consentement' : 'Revoke consent' }}
                </v-btn>
            </v-card-actions>
        </v-card>
    </v-container>
</template>

<script>
import { useSnackbarStore } from "@/stores/snackbar";

const trackers = {
    fr: [
        { name: 'refresh_token', type: 'Cookie', purpose: 'Vous maintenir connecté après identification', lifetime: '7 jours' },
        { name: 'redirectAfterLogin, orcidMode, orcidLinkMode, redirectAfterOrcidLink, returnToProfile, orcidNumberFromAuth', type: 'Stockage de session', purpose: 'Vous ramener sur la bonne page après une connexion CAS ou ORCID', lifetime: 'Fermeture de l’onglet' },
        { name: 'theme', type: 'Stockage local', purpose: 'Mémoriser le thème clair ou sombre choisi', lifetime: 'Jusqu’à effacement' },
        { name: 'ordar_search_history_…', type: 'Stockage local', purpose: 'Conserver les recherches récentes pour pouvoir les relancer', lifetime: 'Jusqu’à effacement' },
        { name: 'ordar_anonymous_token', type: 'Stockage local', purpose: 'Identifiant aléatoire utilisé pour les statistiques et la limitation des tentatives de connexion', lifetime: 'Pas d’expiration automatique ; reste dans le navigateur jusqu’à effacement' },
        { name: 'ordar_cookie_consent', type: 'Cookie', purpose: 'Mémoriser l’état du consentement', lifetime: '365 jours' }
    ],
    en: [
        { name: 'refresh_token', type: 'Cookie', purpose: 'Keep you signed in after login', lifetime: '7 days' },
        { name: 'redirectAfterLogin, orcidMode, orcidLinkMode, redirectAfterOrcidLink, returnToProfile, orcidNumberFromAuth', type: 'Session storage', purpose: 'Bring you back to the right page after a CAS or ORCID login', lifetime: 'Until the tab is closed' },
        { name: 'theme', type: 'Local storage', purpose: 'Remember your light or dark theme choice', lifetime: 'Until cleared' },
        { name: 'ordar_search_history_…', type: 'Local storage', purpose: 'Keep recent searches so you can run them again', lifetime: 'Until cleared' },
        { name: 'ordar_anonymous_token', type: 'Local storage', purpose: 'Random identifier used for statistics and login-attempt limiting', lifetime: 'No automatic expiry; remains in the browser until cleared' },
        { name: 'ordar_cookie_consent', type: 'Cookie', purpose: 'Remember the consent status', lifetime: '365 days' }
    ]
}

export default {
    name: 'Cookies',
    data() {
        return {
            lang: 'fr',
            trackers
        }
    },
    created() {
        this.snackbar = useSnackbarStore()
    },
    methods: {
        revokeCookies() {
            document.cookie = `ordar_cookie_consent=revoked; max-age=${365 * 24 * 60 * 60}; path=/; SameSite=Lax`
            window.dispatchEvent(new Event('cookie-consent-changed'))
            this.snackbar.trigger({
                message: this.lang === 'fr' ? 'Votre consentement aux cookies a été révoqué.' : 'Your cookie consent has been revoked.',
                color: 'success'
            })
        }
    }
}
</script>

<style scoped>
:deep(.v-table) {
    white-space: normal;
}
</style>
