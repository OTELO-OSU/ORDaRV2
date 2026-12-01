<template>
    <v-container fluid class="tutorials-page">
        <v-row class="mb-4">
            <v-col cols="12" md="6" lg="4" v-for="tutorial in visibleTutorials" :key="tutorial.id">
                <v-card
                    max-height="400"
                    max-width="400"
                    variant="outlined"
                    style="cursor: pointer;"
                    @click="navigateToTutorial(tutorial.id)"
                >
                    <v-card-text class="justify-center">
                        <v-img :src="tutorial.image"></v-img>
                    </v-card-text>
                    <v-card-title>{{ tutorial.title }}</v-card-title>
                    <v-card-text>{{ tutorial.description }}</v-card-text>
                </v-card>
            </v-col>
        </v-row>
    </v-container>
</template>

<script>
import { useAuthStore } from "@/stores/authStore";
import { tutorials } from "@/utils/datasetLists";

export default {
    name: "Tutorials",
    data() {
        return {
            tutorials,
        };
    },

    computed: {
        authStore() {
            return useAuthStore();
        },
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
            } else if (roles.has("ROLE_RESEARCHER") || roles.has("ROLE_VERIFIED")) {
                roles.add("ROLE_USER");
            }

            return roles;
        },
        visibleTutorials() {
            return this.tutorials
                .map((tutorial, index) => ({
                    ...tutorial,
                    id: index + 1,
                }))
                .filter((tutorial) => this.expandedRoles.has(tutorial.role) || tutorial.role === "ROLE_USER");
        }
    },
    methods: {
        navigateToTutorial(tutorialId) {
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
.tutorials-page {
    overflow-y: auto;
}
</style>