/**
 * Vuetify plugin configuration
 * Configures Material Design component library with custom dark theme
 */

// src/plugins/vuetify.js
import "vuetify/styles";
import { createVuetify } from "vuetify";
import * as components from "vuetify/components";
import * as directives from "vuetify/directives";
import { aliases, mdi } from "vuetify/iconsets/mdi";

// Try to read saved theme from localStorage (fallback to 'light')
let savedTheme = "light";
try {
  if (typeof window !== "undefined") {
    const s = localStorage.getItem("theme");
    if (s === "light" || s === "dark") savedTheme = s;
  }
} catch (e) {
  // ignore
}

export default createVuetify({
  components,
  directives,
  icons: {
    defaultSet: "mdi",
    aliases,
    sets: {
      mdi,
    },
  },
  theme: {
    defaultTheme: savedTheme,
    themes: {
      dark: {
         dark: true,
          colors: {
            header: "#F2F7F9",
            turquoise: "#3e8340",
            belvedere: "#F39200",
            anchor: "#F2F7F9",
            tab: "#d1ccc8",
            primary: '#005475',
            secondary: '#005B78',
            accent: '#F39200',
            surface: '#F2F7F9',
            error: "#b83c3c",
            info: "#1b70b6",
            success: "#3e8340",
            warning: "#997404",
            white: "#f7e9e9",
          },
      },
      light: {
        dark: false,
        colors: {
          turquoise: "#64d499",
          belvedere: "#f8ebde",
          anchor: "#2a55b3",
          tab: "#ffffff",
          primary: "#1976D2",
          secondary: "#9E9E9E",
          accent: "#448AFF",
          error: "#D32F2F",
          info: "#0288D1",
          success: "#2E7D32",
          warning: "#FBC02D",
          background: "#fbfbfb",
          surface: "#FFFFFF",
        },
      },
    },
  },
});
