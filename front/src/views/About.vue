<template>
    <v-container fluid class="py-8">
        <v-card-title class="text-h4 text-center mb-2 d-flex align-center justify-center">
            <v-icon class="me-2">mdi-information-outline</v-icon>
            <b>{{ lang === 'fr' ? 'À propos d’ORDaR' : 'About ORDaR' }}</b>
        </v-card-title>
        <div class="d-flex justify-center mb-4" role="group" :aria-label="lang === 'fr' ? 'Langue' : 'Language'">
            <v-btn :variant="lang === 'fr' ? 'flat' : 'outlined'" @click="lang = 'fr'">Français</v-btn>
            <v-btn class="ms-2" :variant="lang === 'en' ? 'flat' : 'outlined'" @click="lang = 'en'">English</v-btn>
        </div>
        <v-card flat class="mx-auto" max-width="960">
            <v-card-text v-if="lang === 'fr'">
                <p>ORDaR (OTELo Research Data Repository) est l’entrepôt de données de recherche de l’Observatoire Terre et Environnement de Lorraine (OTELo, UAR 3562 Université de Lorraine – CNRS). Il offre un environnement sécurisé et pérenne pour déposer, décrire et diffuser les jeux de données produits par les laboratoires d’OTELo. Chaque jeu publié reçoit un identifiant pérenne DOI (Digital Object Identifier) attribué via DataCite, qui permet de le citer dans une publication ou un data paper.</p>

                <h2 class="text-h6 mt-6 mb-2">Qui peut déposer ?</h2>
                <p>Le dépôt est réservé aux personnels des unités d’OTELo, après authentification. Chaque dépôt est vérifié et validé par l’équipe d’ORDaR avant publication.</p>

                <h2 class="text-h6 mt-6 mb-2">Modes d’accès aux données</h2>
                <p>Conformément au principe « aussi ouvert que possible, aussi fermé que nécessaire », chaque jeu de données est publié selon l’un des trois modes suivants :</p>
                <ul>
                    <li><b>Ouvert</b> : métadonnées et fichiers librement accessibles.</li>
                    <li><b>Sous embargo</b> : métadonnées accessibles ; fichiers ouverts automatiquement à la date de fin d’embargo fixée par le déposant.</li>
                    <li><b>Restreint</b> : métadonnées accessibles ; fichiers communiqués sur demande motivée, lorsqu’un motif légitime s’oppose à leur ouverture (secret industriel, données personnelles, sécurité, droits de tiers…).</li>
                </ul>

                <h2 class="text-h6 mt-6 mb-2">Des métadonnées ouvertes et interopérables</h2>
                <p>Toutes les métadonnées sont publiques et décrites selon des standards internationaux. Elles sont téléchargeables aux formats DataCite, BibTeX, JSON et Dublin Core, et moissonnables via le protocole OAI-PMH. Elles sont librement réutilisables.</p>

                <h2 class="text-h6 mt-6 mb-2">Licences de réutilisation</h2>
                <p>Chaque jeu de données est publié avec une licence Creative Commons choisie par le déposant parmi CC BY, CC BY-SA, CC BY-NC, CC BY-ND, CC BY-NC-SA et CC BY-NC-ND. Toute réutilisation doit citer le jeu de données avec son DOI.</p>

                <h2 class="text-h6 mt-6 mb-2">Une démarche de science ouverte</h2>
                <p>ORDaR applique les principes FAIR (Faciles à trouver, Accessibles, Interopérables, Réutilisables). Il répond aux exigences de la loi pour une République numérique (2016), du Plan national pour la science ouverte, de la feuille de route science ouverte et du plan Données de la recherche du CNRS, ainsi qu’aux obligations d’ouverture des données des financeurs (ANR, programme européen Horizon Europe).</p>

                <h2 class="text-h6 mt-6 mb-2">Assistant de recherche</h2>
                <p>ORDaR propose un assistant conversationnel fondé sur l’intelligence artificielle pour aider à trouver des jeux de données. Ses réponses sont générées automatiquement et peuvent contenir des erreurs : vérifiez-les toujours sur les fiches des jeux de données.</p>
            </v-card-text>

            <v-card-text v-else>
                <p>ORDaR (OTELo Research Data Repository) is the research data repository of the Observatoire Terre et Environnement de Lorraine (OTELo, UAR 3562, Université de Lorraine – CNRS). It provides a secure, long-term environment to deposit, describe and share datasets produced by OTELo laboratories. Each published dataset receives a persistent DOI (Digital Object Identifier) registered with DataCite, so that it can be cited in a publication or a data paper.</p>

                <h2 class="text-h6 mt-6 mb-2">Who can deposit?</h2>
                <p>Deposit is restricted to authenticated staff of OTELo research units. Every deposit is checked and approved by the ORDaR team before publication.</p>

                <h2 class="text-h6 mt-6 mb-2">Access modes</h2>
                <p>Following the principle “as open as possible, as closed as necessary”, each dataset is published in one of three modes:</p>
                <ul>
                    <li><b>Open</b>: metadata and files freely available.</li>
                    <li><b>Embargoed</b>: metadata available; files opened automatically on the embargo end date set by the depositor.</li>
                    <li><b>Restricted</b>: metadata available; files provided on justified request, when a legitimate reason prevents opening them (trade secrets, personal data, security, third-party rights, etc.).</li>
                </ul>

                <h2 class="text-h6 mt-6 mb-2">Open, interoperable metadata</h2>
                <p>All metadata are public and described using international standards. They can be downloaded as DataCite, BibTeX, JSON and Dublin Core, and harvested through OAI-PMH. They are freely reusable.</p>

                <h2 class="text-h6 mt-6 mb-2">Reuse licences</h2>
                <p>Each dataset is published under a Creative Commons licence chosen by the depositor from CC BY, CC BY-SA, CC BY-NC, CC BY-ND, CC BY-NC-SA and CC BY-NC-ND. Any reuse must cite the dataset with its DOI.</p>

                <h2 class="text-h6 mt-6 mb-2">Open science</h2>
                <p>ORDaR follows the FAIR principles (Findable, Accessible, Interoperable, Reusable). It meets the requirements of the French Digital Republic Act (2016), the French National Plan for Open Science, the CNRS Open Science Roadmap and Research Data Plan, and the data-sharing obligations of funders (ANR, Horizon Europe).</p>

                <h2 class="text-h6 mt-6 mb-2">Search assistant</h2>
                <p>ORDaR offers an AI-based conversational assistant to help you find datasets. Its answers are generated automatically and may contain errors: always check them against the dataset pages.</p>
            </v-card-text>
        </v-card>
    </v-container>
</template>

<script>
export default {
    name: 'About',
    data() {
        return {
            lang: 'fr'
        }
    }
}
</script>
