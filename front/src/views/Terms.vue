<template>
    <v-container fluid class="py-8">
        <v-card-title class="text-h4 text-center d-flex align-center justify-center">
            <v-icon class="me-2">mdi-clipboard-text-search-outline</v-icon>
            <b>{{ lang === 'fr' ? 'Mentions légales et conditions d’utilisation' : 'Legal notice and terms of use' }}</b>
        </v-card-title>
        <div class="d-flex justify-center mb-4" role="group" :aria-label="lang === 'fr' ? 'Langue' : 'Language'">
            <v-btn :variant="lang === 'fr' ? 'flat' : 'outlined'" @click="lang = 'fr'">Français</v-btn>
            <v-btn class="ms-2" :variant="lang === 'en' ? 'flat' : 'outlined'" @click="lang = 'en'">English</v-btn>
        </div>
        <p class="text-center text-medium-emphasis mb-4">
            <i>{{ lang === 'fr' ? 'Mise à jour proposée : 6 novembre 2026' : 'Proposed update: November 6, 2026' }}</i>
        </p>
        <v-card flat class="mx-auto" max-width="960">
            <v-card-text v-if="lang === 'fr'">
                <h2 class="text-h5 mb-3">1. Mentions légales</h2>
                <ul>
                    <li><b>Éditeur :</b> Centre national de la recherche scientifique (CNRS), 3 rue Michel-Ange, 75016 Paris, pour l’Observatoire Terre et Environnement de Lorraine (OTELo, UAR 3562 Université de Lorraine – CNRS), 15 avenue du Charmois, 54500 Vandœuvre-lès-Nancy.</li>
                    <li><b>Directeur de la publication :</b> Thierry Dauxois, président-directeur général du CNRS.</li>
                    <li><b>Responsable de la rédaction :</b> Raphaël Pik, directeur d’OTELo.</li>
                    <li><b>Hébergement :</b> OSU OTELo, 15 avenue du Charmois, 54500 Vandœuvre-lès-Nancy – tél. 03 72 74 14 14.</li>
                    <li><b>Propriété intellectuelle :</b> la structure du site, ses textes, logos et marques sont protégés. Toute utilisation des noms ou logos du CNRS, de l’Université de Lorraine ou d’OTELo nécessite une autorisation écrite préalable. Les jeux de données et leurs métadonnées sont réutilisables selon la licence indiquée sur chaque fiche.</li>
                    <li><b>Liens hypertextes :</b> la présence d’un lien vers un site tiers ne vaut pas validation de son contenu, dont l’éditeur n’est pas responsable.</li>
                </ul>

                <h2 class="text-h5 mt-6 mb-3">2. Conditions générales d’utilisation</h2>
                <p><b>Objet.</b> Les présentes conditions régissent l’utilisation d’ORDaR. Toute utilisation du service vaut acceptation de ces conditions.</p>
                <p><b>Accès.</b> La consultation des métadonnées et des jeux de données ouverts est libre et gratuite. Le dépôt est réservé aux personnels des unités d’OTELo, authentifiés par un compte ORDaR, par la fédération d’identités (CAS) ou par ORCID. L’éditeur peut suspendre l’accès pour maintenance ou en cas d’usage abusif.</p>
                <p><b>Engagements du déposant.</b> Le déposant garantit qu’il est autorisé à diffuser les données déposées et que leur diffusion respecte les droits des tiers, le secret industriel et commercial, la protection du potentiel scientifique et technique de la Nation et la réglementation sur les données personnelles. Il ne dépose aucune donnée personnelle sans base légale ni information préalable des personnes concernées, et privilégie l’anonymisation. Il choisit la licence et le mode d’accès de son jeu de données.</p>
                <p><b>Pérennité des publications.</b> Un jeu de données publié avec un DOI ne peut pas être supprimé : il peut être corrigé par une nouvelle version, ou retiré pour un motif légitime, auquel cas une page de retrait reste accessible au DOI.</p>
                <p><b>Réutilisation.</b> Toute réutilisation respecte la licence du jeu de données et le cite avec son DOI.</p>
                <p><b>Assistant conversationnel (intelligence artificielle).</b> Vous échangez avec un système d’intelligence artificielle, et non avec une personne. Il s’appuie sur Albert, le service d’IA de l’État opéré par la DINUM et hébergé en France. Ses réponses sont générées automatiquement à partir des métadonnées d’ORDaR et peuvent être inexactes ou incomplètes : vérifiez-les sur les fiches des jeux de données. Ne saisissez pas de données personnelles ou confidentielles dans vos questions.</p>
                <p><b>Responsabilité.</b> L’éditeur met en œuvre les moyens raisonnables pour assurer la disponibilité et l’intégrité du service, sans garantie de résultat. Les jeux de données sont fournis en l’état, sous la responsabilité scientifique de leurs auteurs.</p>
                <p><b>Modification.</b> Ces conditions peuvent être modifiées ; la date de mise à jour figure en tête de page.</p>

                <h2 class="text-h5 mt-6 mb-3">3. Données personnelles</h2>
                <p><b>Responsable de traitement.</b> Le Centre national de la recherche scientifique (CNRS), représenté par le directeur d’OTELo, 15 avenue du Charmois, 54500 Vandœuvre-lès-Nancy.</p>
                <p><b>Délégué à la protection des données (DPD).</b> CNRS – Service protection des données, 2 rue Jean Zay, 54519 Vandœuvre-lès-Nancy Cedex – <a href="mailto:dpd.demandes@cnrs.fr">dpd.demandes@cnrs.fr</a>.</p>
                <p><b>Finalités et base légale.</b> Les traitements sont nécessaires à l’exécution d’une mission d’intérêt public dont est investi l’établissement — la diffusion des résultats de la recherche (article 6.1.e du RGPD, article L. 112-1 du Code de la recherche). Les durées ci-dessous indiquent les durées actuellement configurées ou, lorsqu’aucune suppression automatique n’est prévue, le fonctionnement actuel du service.</p>
                <v-table density="compact" class="mb-4">
                    <thead><tr><th>Finalité</th><th>Données</th><th>Conservation actuelle</th></tr></thead>
                    <tbody><tr v-for="row in purposes.fr" :key="row.purpose"><td>{{ row.purpose }}</td><td>{{ row.data }}</td><td>{{ row.retention }}</td></tr></tbody>
                </v-table>
                <p><b>Destinataires.</b></p>
                <ul>
                    <li>Les administrateurs habilités d’ORDaR, pour l’ensemble des données.</li>
                    <li>Le public, pour les noms, prénoms, identifiants ORCID et affiliations figurant dans les métadonnées publiées. Ces métadonnées sont transmises à DataCite (Hanovre, Allemagne) pour l’enregistrement des DOI et peuvent être moissonnées par des services tiers via OAI-PMH. Les adresses e-mail ne sont pas publiées.</li>
                    <li>La Direction interministérielle du numérique (DINUM), pour les questions posées à l’assistant et traitées par son API Albert.</li>
                </ul>
                <p><b>Transferts hors Union européenne.</b> ORDaR n’effectue pas de transfert de données hors de l’Union européenne : le service est hébergé par l’OSU OTELo et l’API Albert est hébergée en France. Les métadonnées publiées sont, par nature, consultables dans le monde entier. La connexion via ORCID est régie par la politique de confidentialité d’ORCID, Inc. (États-Unis).</p>
                <p><b>Vos droits.</b> Conformément au RGPD et à la loi n° 78-17 du 6 janvier 1978 modifiée, vous disposez d’un droit d’accès, de rectification, d’effacement, de limitation et d’opposition au traitement de vos données, ainsi que du droit de définir des directives relatives à leur sort après votre décès. Les contributeurs peuvent mettre à jour leurs données depuis leur compte. Les comptes inactifs ne sont pas supprimés automatiquement après 12 mois : vos informations de compte sont conservées tant que le compte existe. Le droit à l’effacement et le droit d’opposition peuvent être limités pour les métadonnées d’un jeu de données publié lorsque leur conservation est nécessaire à des fins de recherche scientifique ou d’archivage (article 17.3.d du RGPD).</p>
                <p><b>Exercer vos droits.</b> Pour demander l’accès, la rectification ou la suppression de vos données personnelles, écrivez au DPD du CNRS à <a href="mailto:dpd.demandes@cnrs.fr">dpd.demandes@cnrs.fr</a> ou par courrier à l’adresse ci-dessus, en précisant que votre demande concerne ORDaR. Les noms et autres métadonnées déjà associés à un jeu de données publié peuvent rester accessibles avec ce jeu et son DOI.</p>
                <p><b>Réclamation.</b> Si vous estimez, après nous avoir contactés, que vos droits ne sont pas respectés, vous pouvez adresser une réclamation à la CNIL, en ligne sur <a href="https://www.cnil.fr/fr/plaintes" target="_blank" rel="noopener">cnil.fr/fr/plaintes</a> ou par courrier : CNIL, 3 place de Fontenoy, TSA 80715, 75334 Paris Cedex 07.</p>
                <p>Les traceurs utilisés sont décrits dans la page <router-link to="/cookies">Cookies</router-link>.</p>

                <h2 class="text-h5 mt-6 mb-3">4. Accessibilité</h2>
                <p>Le CNRS s’engage à rendre ORDaR accessible conformément à l’article 47 de la loi n° 2005-102 du 11 février 2005.</p>
                <ul>
                    <li><b>État de conformité :</b> ORDaR est non conforme au référentiel général d’amélioration de l’accessibilité (RGAA) version 4.1, faute d’audit réalisé à ce jour. Cette déclaration devra être mise à jour après audit.</li>
                    <li><b>Retour d’information :</b> si vous ne pouvez pas accéder à un contenu, contactez l’équipe ORDaR via le <router-link to="/contact">formulaire de contact</router-link> pour obtenir une alternative accessible.</li>
                    <li><b>Voies de recours :</b> si vous n’obtenez pas de réponse satisfaisante, vous pouvez saisir le <a href="https://formulaire.defenseurdesdroits.fr" target="_blank" rel="noopener">Défenseur des droits</a> ou lui écrire : Défenseur des droits, Libre réponse 71120, 75342 Paris Cedex 07.</li>
                </ul>
            </v-card-text>

            <v-card-text v-else>
                <h2 class="text-h5 mb-3">1. Legal notice</h2>
                <ul>
                    <li><b>Publisher:</b> Centre national de la recherche scientifique (CNRS), 3 rue Michel-Ange, 75016 Paris, France, on behalf of the Observatoire Terre et Environnement de Lorraine (OTELo, UAR 3562 Université de Lorraine – CNRS), 15 avenue du Charmois, 54500 Vandœuvre-lès-Nancy, France.</li>
                    <li><b>Publication director:</b> Thierry Dauxois, President and CEO of CNRS.</li>
                    <li><b>Editorial manager:</b> Raphaël Pik, director of OTELo.</li>
                    <li><b>Hosting:</b> OSU OTELo, 15 avenue du Charmois, 54500 Vandœuvre-lès-Nancy, France – phone +33 3 72 74 14 14.</li>
                    <li><b>Intellectual property:</b> the site’s structure, texts, logos and trademarks are protected. Any use of the CNRS, Université de Lorraine or OTELo names or logos requires prior written permission. Datasets and their metadata may be reused under the licence shown on each dataset page.</li>
                    <li><b>Links:</b> a link to a third-party site does not imply endorsement of its content, for which the publisher is not responsible.</li>
                </ul>

                <h2 class="text-h5 mt-6 mb-3">2. Terms of use</h2>
                <p><b>Purpose.</b> These terms govern the use of ORDaR. Using the service means accepting them.</p>
                <p><b>Access.</b> Browsing metadata and open datasets is free of charge. Deposit is restricted to staff of OTELo research units, authenticated with an ORDaR account, through the identity federation (CAS) or ORCID. The publisher may suspend access for maintenance or in case of misuse.</p>
                <p><b>Depositor commitments.</b> Depositors warrant that they are entitled to share the data they deposit and that sharing it respects third-party rights, trade secrets, the protection of France’s scientific and technical potential, and data protection law. They do not deposit personal data without a legal basis and prior information of the people concerned, and favour anonymisation. They choose the licence and access mode of their dataset.</p>
                <p><b>Persistence.</b> A dataset published with a DOI cannot be deleted. It can be corrected through a new version, or withdrawn for a legitimate reason, in which case a withdrawal page remains available at the DOI.</p>
                <p><b>Reuse.</b> Any reuse must comply with the dataset’s licence and cite it with its DOI.</p>
                <p><b>Conversational assistant (artificial intelligence).</b> You are interacting with an artificial intelligence system, not a person. It relies on Albert, the French government AI service operated by DINUM and hosted in France. Its answers are generated automatically from ORDaR metadata and may be inaccurate or incomplete: check them against the dataset pages. Do not enter personal or confidential information in your questions.</p>
                <p><b>Liability.</b> The publisher takes reasonable steps to keep the service available and its content intact, without any guarantee of result. Datasets are provided as is, under the scientific responsibility of their authors.</p>
                <p><b>Changes.</b> These terms may change; the last update date is shown at the top of this page.</p>

                <h2 class="text-h5 mt-6 mb-3">3. Personal data</h2>
                <p><b>Controller.</b> Centre national de la recherche scientifique (CNRS), represented by the director of OTELo, 15 avenue du Charmois, 54500 Vandœuvre-lès-Nancy, France.</p>
                <p><b>Data Protection Officer (DPO).</b> CNRS – Service protection des données, 2 rue Jean Zay, 54519 Vandœuvre-lès-Nancy Cedex, France – <a href="mailto:dpd.demandes@cnrs.fr">dpd.demandes@cnrs.fr</a>.</p>
                <p><b>Purposes and legal basis.</b> Processing is necessary for a task carried out in the public interest — disseminating research results (Article 6(1)(e) GDPR; Article L. 112-1 of the French Research Code). The periods below describe the periods currently configured or, where no automatic deletion is configured, how the service currently operates.</p>
                <v-table density="compact" class="mb-4">
                    <thead><tr><th>Purpose</th><th>Data</th><th>Current retention</th></tr></thead>
                    <tbody><tr v-for="row in purposes.en" :key="row.purpose"><td>{{ row.purpose }}</td><td>{{ row.data }}</td><td>{{ row.retention }}</td></tr></tbody>
                </v-table>
                <p><b>Recipients.</b></p>
                <ul>
                    <li>Authorised ORDaR administrators, for all data.</li>
                    <li>The public, for authors’ names, ORCID iDs and affiliations in published metadata. These metadata are sent to DataCite (Hanover, Germany) to register DOIs and can be harvested by third-party services through OAI-PMH. Email addresses are not published.</li>
                    <li>The French interministerial digital directorate (DINUM), for questions asked to the assistant and processed by its Albert API.</li>
                </ul>
                <p><b>Transfers outside the European Union.</b> ORDaR does not transfer data outside the European Union: the service is hosted by OSU OTELo and the Albert API is hosted in France. Published metadata are, by nature, accessible worldwide. Signing in with ORCID is governed by the privacy policy of ORCID, Inc. (United States).</p>
                <p><b>Your rights.</b> Under the GDPR and the amended French Data Protection Act of 6 January 1978, you have the right to access, rectify and erase your data, to restrict or object to its processing, and to give instructions on what happens to it after your death. Contributors can update their data from their account. Inactive accounts are not automatically deleted after 12 months: account information is retained for as long as the account exists. The rights to erasure and to object may be limited for the metadata of a published dataset where keeping them is necessary for scientific research or archiving purposes (Article 17(3)(d) GDPR).</p>
                <p><b>How to exercise your rights.</b> To request access to, correction or deletion of your personal data, write to the CNRS DPO at <a href="mailto:dpd.demandes@cnrs.fr">dpd.demandes@cnrs.fr</a> or by post to the address above, stating that your request concerns ORDaR. Names and other metadata already associated with a published dataset may remain available with that dataset and its DOI.</p>
                <p><b>Complaints.</b> If, after contacting us, you believe your rights are not respected, you can lodge a complaint with the CNIL at <a href="https://www.cnil.fr/fr/plaintes" target="_blank" rel="noopener">cnil.fr/fr/plaintes</a> or by post: CNIL, 3 place de Fontenoy, TSA 80715, 75334 Paris Cedex 07, France.</p>
                <p>Trackers used by the site are described on the <router-link to="/cookies">Cookies</router-link> page.</p>

                <h2 class="text-h5 mt-6 mb-3">4. Accessibility</h2>
                <p>CNRS is committed to making ORDaR accessible in accordance with Article 47 of French Law No. 2005-102 of 11 February 2005.</p>
                <ul>
                    <li><b>Compliance status:</b> ORDaR is not compliant with the French accessibility framework RGAA version 4.1, as no audit has been carried out yet. This statement must be updated after an audit.</li>
                    <li><b>Feedback:</b> if you cannot access some content, contact the ORDaR team through the <router-link to="/contact">contact form</router-link> to get an accessible alternative.</li>
                    <li><b>Remedies:</b> if you do not get a satisfactory answer, you can refer the matter to the <a href="https://formulaire.defenseurdesdroits.fr" target="_blank" rel="noopener">Défenseur des droits</a> or write to: Défenseur des droits, Libre réponse 71120, 75342 Paris Cedex 07, France.</li>
                </ul>
            </v-card-text>
        </v-card>
    </v-container>
</template>

<script>
const purposes = {
    fr: [
        { purpose: 'Gestion des comptes et authentification', data: 'Nom, prénom, e-mail, mot de passe chiffré (comptes locaux), identifiant CAS ou ORCID iD, établissement, domaines de recherche, rôle', retention: 'Tant que le compte existe. Aucune suppression automatique après une période d’inactivité.' },
        { purpose: 'Publication des jeux de données et attribution des DOI', data: 'Nom, prénom, ORCID iD et affiliation des auteurs et contributeurs', retention: 'Durée de publication du jeu de données' },
        { purpose: 'Notifications de nouveaux jeux de données', data: 'E-mail et abonnements choisis', retention: 'Jusqu’au désabonnement ou à la suppression du compte' },
        { purpose: 'Demandes d’accès aux jeux restreints', data: 'Nom, e-mail et motif de la demande', retention: 'Pas de purge automatique configurée ; conservées jusqu’à leur suppression manuelle.' },
        { purpose: 'Réponses aux messages du formulaire de contact', data: 'Nom, e-mail et contenu du message', retention: 'Pas de purge automatique configurée dans ORDaR ; les messages peuvent rester dans les outils de messagerie jusqu’à leur suppression.' },
        { purpose: 'Sécurité du service', data: 'Adresse IP, identifiant aléatoire du navigateur, date et heure', retention: 'Pas de purge automatique globale configurée ; la durée dépend du stockage concerné.' },
        { purpose: 'Statistiques de consultation et de téléchargement', data: 'Identifiants de compte ou identifiants de navigateur enregistrés dans les listes de statistiques', retention: 'Les identifiants ne sont pas purgés automatiquement et peuvent être conservés sans durée limite définie.' },
        { purpose: 'Assistant conversationnel', data: 'Questions saisies et 6 derniers messages transmis à l’API Albert', retention: 'Non conservées par ORDaR' }
    ],
    en: [
        { purpose: 'Account management and authentication', data: 'Name, email, hashed password (local accounts), CAS identifier or ORCID iD, institution, research fields and role', retention: 'While the account exists. Accounts are not automatically deleted after a period of inactivity.' },
        { purpose: 'Dataset publication and DOI registration', data: 'Authors’ and contributors’ names, ORCID iDs and affiliations', retention: 'As long as the dataset is published' },
        { purpose: 'New dataset notifications', data: 'Email and chosen subscriptions', retention: 'Until unsubscription or account deletion' },
        { purpose: 'Requests for access to restricted datasets', data: 'Name, email and reason for the request', retention: 'No automatic purge is configured; records are kept until manually deleted.' },
        { purpose: 'Replies to contact form messages', data: 'Name, email and message', retention: 'No automatic purge is configured in ORDaR; messages may remain in email systems until deleted.' },
        { purpose: 'Service security', data: 'IP address, random browser identifier, date and time', retention: 'No overall automatic purge is configured; retention depends on the storage system.' },
        { purpose: 'View and download statistics', data: 'Account identifiers or browser identifiers recorded in statistics lists', retention: 'Identifiers are not automatically purged and may be kept without a defined time limit.' },
        { purpose: 'Conversational assistant', data: 'Questions and the last 6 messages sent to the Albert API', retention: 'Not stored by ORDaR' }
    ]
}

export default {
    name: 'Terms',
    data() {
        return {
            lang: 'fr',
            purposes
        }
    }
}
</script>
