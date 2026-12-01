<template>
    <section class="tutorials-layout">
        <header class="tutorials-header">
            <v-card-title class="text-h4 text-center">
                <v-icon class="me-2">mdi-school-outline</v-icon>
                <b>Tutorials</b>
            </v-card-title>
            <v-card-subtitle class="text-center mb-4">
                {{ subtitle[currentTutorialId? currentTutorialId : 0] }}.
            </v-card-subtitle>
        </header>

        <div class="tutorials-content">
            <router-view />
        </div>

        <footer v-if="currentTutorialId" class="tutorials-footer mb-2">
            <v-divider thickness="2" class="opacity-35 w-100" color="blue-darken-4"></v-divider>

            <v-sheet class="pa-4" rounded="lg">
                <div class="d-flex flex-column flex-md-row align-center justify-space-between ga-4">
                    <v-btn
                        prepend-icon="mdi-chevron-left"
                        variant="text"
                        :disabled="!previousTutorialId"
                        @click="navigateToTutorial(previousTutorialId)"
                    >
                        Previous
                    </v-btn>

                    <v-pagination
                        v-model="paginationPage"
                        :length="visibleTutorialIds.length"
                        :total-visible="7"
                        density="comfortable"
                    ></v-pagination>

                    <v-btn
                        append-icon="mdi-chevron-right"
                        variant="text"
                        :disabled="!nextTutorialId"
                        @click="navigateToTutorial(nextTutorialId)"
                    >
                        Next
                    </v-btn>
                </div>
            </v-sheet>
        </footer>
    </section>
</template>

<script>
import { useAuthStore } from "@/stores/authStore";
import { tutorials } from "@/utils/datasetLists";

export default {
    name: "TutorialsLayout",
    data() {
        return {
            tutorials,
            subtitle: ["Learn how to use the platform and its features"].concat(tutorials.map(tutorial => tutorial.description))
        };
    },
    computed: {
        expandedRoles() {
            const roles = new Set(this.authStore.user?.roles || []);

            if (roles.has("ROLE_ADMIN") || roles.has("ROLE_RESTRICTED_ADMIN")) {
                roles.add("ROLE_ADMIN");
                roles.add("ROLE_REVIEWER");
                roles.add("ROLE_RESEARCHER");
                roles.add("ROLE_USER");
            } else if (roles.has("ROLE_REVIEWER")) {
                roles.add("ROLE_RESEARCHER");
                roles.add("ROLE_USER");
            } else {
                roles.add("ROLE_USER");
            }

            return roles;
        },
        visibleTutorialIds() {
            return this.tutorials
                .map((tutorial, index) => ({
                    id: index + 1,
                    role: tutorial.role,
                }))
                .filter(({ role }) => this.expandedRoles.has(role) || role === "ROLE_USER")
                .map(({ id }) => id);
        },
        currentTutorialId() {
            const tutorialId = Number(this.$route.path.split("/").pop());
            return Number.isInteger(tutorialId) ? tutorialId : null;
        },
        currentTutorialIndex() {
            return this.visibleTutorialIds.indexOf(this.currentTutorialId);
        },
        currentTutorialTitle() {
            if (!this.currentTutorialId) {
                return "Choose a tutorial";
            }

            return this.tutorials[this.currentTutorialId - 1]?.title || "Tutorials";
        },
        previousTutorialId() {
            if (this.currentTutorialIndex <= 0) {
                return null;
            }

            return this.visibleTutorialIds[this.currentTutorialIndex - 1];
        },
        nextTutorialId() {
            if (this.currentTutorialIndex === -1) {
                return this.visibleTutorialIds[0] || null;
            }

            return this.visibleTutorialIds[this.currentTutorialIndex + 1] || null;
        },
        paginationPage: {
            get() {
                return this.currentTutorialIndex >= 0 ? this.currentTutorialIndex + 1 : 1;
            },
            set(page) {
                const tutorialId = this.visibleTutorialIds[page - 1];
                this.navigateToTutorial(tutorialId);
            }
        }
    },
    created() {
        this.authStore = useAuthStore();
    },
    methods: {
        navigateToTutorial(tutorialId) {
            if (!tutorialId) {
                return;
            }

            this.$router.push(`/tutorials/${tutorialId}`);
        }
    },
    mounted() {
        document.documentElement.classList.add("overflow-y-hidden");
    },
    beforeUnmount() {
        document.documentElement.classList.remove("overflow-y-hidden");
    },
};
</script>

<style scoped>
.tutorials-layout {
    display: flex;
    flex-direction: column;
    /* exactly the area between the app bar and the footer */
    height: calc(100dvh - var(--v-layout-top, 0px) - var(--v-layout-bottom, 0px));
    overflow: hidden;
}

.tutorials-header,
.tutorials-footer {
    flex: 0 0 auto;
}

.tutorials-content {
    flex: 1 1 auto;
    min-height: 0;        /* lets the flex child shrink so it can scroll */
    overflow-y: auto;     /* the ONLY scrollable element */
}

.tutorials-footer {
    background: rgb(var(--v-theme-surface));
}
</style>