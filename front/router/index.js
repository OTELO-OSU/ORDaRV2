/**
 * Vue Router configuration
 * Defines application routes and navigation guards for authentication and authorization
 */

import { createRouter, createWebHistory } from "vue-router";
import { useAuthStore } from "@/stores/authStore";
import { useSnackbarStore } from "@/stores/snackbar";

// Import view components
import Home from "@/views/Home.vue";
import SearchResults from "@/views/SearchResults.vue";
import DatasetDetails from "@/views/ShowDataset.vue";
import Login from "@/views/Login.vue";
import SignUp from "@/views/SignUp.vue";
import SignUpOAuth from "@/views/SignUpOAuth.vue";
import EmailValidation from "@/views/EmailValidation.vue";
import Admin from "@/views/Admin.vue";
import OrcidCallback from "@/views/OrcidCallback.vue";
import CasCallback from "@/views/CasCallback.vue";
import UserProfile from "@/views/UserProfile.vue";
import PasswordReset from "@/views/PasswordReset.vue";
import DatasetFormPage from "@/views/DatasetFormPage.vue";
import Terms from "@/views/Terms.vue";
import Contact from "@/views/Contact.vue";
import About from "@/views/About.vue";
import AuthorPage from "@/views/AuthorPage.vue";
import Review from "@/views/Review.vue";
import GrandAccess from "@/views/GiveAccess.vue";
import DeclareAuthor from "@/views/DeclareAuthor.vue";
import TutorialsLayout from "@/components/TutorialsLayout.vue";
import Tutorials from "@/views/tutorials/Tutorials.vue";
import accountTutorial from "@/views/tutorials/accountTutorial.vue";
import addDatasetTutorial from "@/views/tutorials/addDatasetTutorial.vue";
import manageDatasetTutorial from "@/views/tutorials/manageDatasetTutorial.vue";
import searchTutorial from "@/views/tutorials/searchTutorial.vue";
import visuTutorial from "@/views/tutorials/visuTutorial.vue";
import adminTutorial from "@/views/tutorials/adminTutorial.vue";
import reviewTutorial from "@/views/tutorials/reviewTutorial.vue";
import resultsTutorial from "@/views/tutorials/resultsTutorial.vue";
import authorTutorial from "@/views/tutorials/authorTutorial.vue";
import Cookies from "@/views/Cookies.vue";

/**
 * Application routes
 * Each route can have meta fields for access control:
 * - requiresVerified: requires both email validation and ROLE_VERIFIED
 * - requiresRole: requires specific role (e.g., 'ROLE_ADMIN')
 */
const routes = [
  { path: "/", name: "Home", component: Home },
  { path: "/terms", name: "Terms", component: Terms},
  { path: "/contact", name: "Contact", component: Contact},
  { path: "/about", name: "About", component: About},
  { path: "/cookies", name: "Cookies", component: Cookies},
  { path: "/author/:id", name: "AuthorPage", component: AuthorPage, props: true },
  { path: "/search", name: "SearchResults", component: SearchResults },
  { path: "/category/:category", name: "CategoryResults", component: SearchResults, props: true, }, //Use same component as SearchResults and Pass route params as props to component
  // The `(.*)` param allows encoded or raw slashes to be included in the DOI.
  { path: "/data/show/:DOI(.*)", name: "DatasetDetails", component: DatasetDetails, props: true}, 
  { path: "/data/edit/:id", name: "ModifyDataset", component: DatasetFormPage, props: { file_workflow: 'modifyData' }, meta: { requiresRole: ['ROLE_COMPLETED'] }}, 
  { path: "/login", name: "Login", component: Login },
  { path: "/inscription", name: "SignUp", component: SignUp },
  { path: "/inscription-oauth", name: "SignUpOAuth", component: SignUpOAuth },
  { path: "/signup", name: "SignUpOAuth", component: SignUpOAuth},
  { path: "/mail/validation", name: "EmailValidation", component: EmailValidation },
  { path: "/orcid", name: "OrcidCallback", component: OrcidCallback },
  { path: "/callbackCas", name: "CasCallback", component: CasCallback },
  { path: "/profile", name: "UserProfile", component: UserProfile, meta: { requiresRole: ['ROLE_VERIFIED'] } },
  { path: "/reinitialisation", name: "PasswordReset", component: PasswordReset },
  { path: "/add-dataset", name: "AddDataset", component: DatasetFormPage, props: { file_workflow: 'addData' }, meta: { requiresRole: ['ROLE_COMPLETED'] } },
  { path: "/administration", name: "Admin", component: Admin, meta: { requiresRole: ['ROLE_ADMIN', 'ROLE_RESTRICTED_ADMIN'] } },
  { path: "/review", name: "Review", component: Review, meta: { requiresRole: ['ROLE_ADMIN', 'ROLE_RESTRICTED_ADMIN', 'ROLE_REVIEWER'] } },
  { path: "/grant-access/:doiPrefix/:doiSuffix/:askingUserId/:name?", name: "GrantAccess", component: GrandAccess, props: true, meta: { requiresRole: ['ROLE_VERIFIED'] } },
  { path: "/addAuthor/:doiPrefix/:doiSuffix/:userId/:name?", name: "DeclareAuthor", component: DeclareAuthor, props: true, meta: { requiresRole: ['ROLE_VERIFIED'] } },
  {
    path: "/tutorials",
    component: TutorialsLayout,
    children: [
      { path: "", name: "Tutorials", component: Tutorials },
      { path: "4", name: "AccountTutorial", component: accountTutorial },
      { path: "3", name: "AddDatasetTutorial", component: addDatasetTutorial, meta: { requiresRole: ['ROLE_VERIFIED'] } },
      { path: "5", name: "ManageDatasetTutorial", component: manageDatasetTutorial, meta: { requiresRole: ['ROLE_VERIFIED'] } },
      { path: "1", name: "SearchTutorial", component: searchTutorial },
      { path: "6", name: "VisualizationTutorial", component: visuTutorial },
      { path: "7", name: "AdminTutorial", component: adminTutorial, meta: { requiresRole: ['ROLE_ADMIN', 'ROLE_RESTRICTED_ADMIN'] } },
      { path: "8", name: "ReviewTutorial", component: reviewTutorial, meta: { requiresRole: ['ROLE_ADMIN', 'ROLE_RESTRICTED_ADMIN', 'ROLE_REVIEWER'] } },
      { path: "2", name: "ResultsTutorial", component: resultsTutorial},
      { path: "9", name: "AuthorTutorial", component: authorTutorial}
    ]
  }
];

const router = createRouter({
  history: createWebHistory(),
  routes,
});

// Global navigation guard for authentication and authorization
router.beforeEach((to, from, next) => {
  const auth = useAuthStore();
  const snackbar = useSnackbarStore();

  // If route doesn't require any specific role, allow
  const requiredRoles = to.meta && to.meta.requiresRole ? to.meta.requiresRole : null;
  if (!requiredRoles) return next();

  // If not logged in, redirect to login and preserve destination
  if (!auth.accessToken) {
    return next({ name: 'Login', query: { redirect: to.fullPath } });
  }

  // User is logged in: check roles
  const userRoles = (auth.user && Array.isArray(auth.user.roles)) ? auth.user.roles : [];
  const permitted = requiredRoles.some(r => userRoles.includes(r));
  if (permitted) return next();

  if (requiredRoles.includes('ROLE_COMPLETED')) {
    snackbar.trigger({
    message: `Access denied — please complete your informations on the profile page and wait for an admin to give you a role.`,
    color: 'warning',
    icon: 'mdi-lock',
  });
    return next({ name: 'UserProfile' });
  }

  // Logged in but not authorized: show snackbar and return to previous page (or home)
  snackbar.trigger({
    message: `Access denied — required role: ${requiredRoles.map(r => r.toLowerCase()).join(', ').replace('role_', '')}`,
    color: 'warning',
    icon: 'mdi-lock',
  });

  const fallback = (from && from.fullPath && from.fullPath !== to.fullPath) ? from.fullPath : '/';
  return next({ path: fallback });
});

export default router;
