/**
 * Main application entry point
 * Initializes Vue app with required plugins: Pinia state management, Vue Router, and Vuetify UI framework
 */

import { createApp } from "vue";
import { createPinia } from "pinia";
import "./style.css";
import App from "./App.vue";
import router from "../router";
import vuetify from "./plugins/vuetify";
import { useAuthStore } from "@/stores/authStore";
import "@mdi/font/css/materialdesignicons.css";
import "altcha"; // registers the <altcha-widget> custom element (self-hosted, open-source captcha)

// Create Vue application instance
const app = createApp(App);

// Initialize Pinia store (the access token is kept in memory only, see authStore.js)
const pinia = createPinia();
app.use(pinia);

// Attempt a silent session restore via the HttpOnly refresh cookie before the router's
// first navigation guard runs, so a page reload doesn't look like a logout.
const authStore = useAuthStore();
authStore.restoreSession().finally(() => {
  app.use(router);   // Routing
  app.use(vuetify);  // UI components
  app.mount("#app");
});

