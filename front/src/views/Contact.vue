<template>
    <v-container fluid class="py-8">
        <v-card-title class="text-h4 text-center">
        <v-icon class="me-2">mdi-message-processing-outline</v-icon>
        <b>Contact</b>
        </v-card-title>
        <v-card-subtitle class="text-center mb-4">
            <p>Feel free to reach out to us with any questions or feedback!</p>
            <p>Please note that we will respond to your message on the mail you provide.</p>
        </v-card-subtitle>
        <v-card flat>
            <v-card-text>
                Subject:
                <v-select class="mt-2" v-model="selectedSubject" :items="subjects" label="Select Subject" outlined dense></v-select>
                Message:
                <v-textarea class="mt-2" v-model="message" label="Your Message" outlined dense></v-textarea>
                Email: 
                <v-text-field class="mt-2" v-model="email" label="Your Email" outlined dense></v-text-field>
                <captcha-widget ref="captchaWidget" class="mt-2" v-model="altchaPayload"></captcha-widget>
                <v-btn class="mt-4" color="primary" @click="sendMessage">Send</v-btn>
            </v-card-text> 
        </v-card>
    </v-container>
</template>

<script>    
import { useSnackbarStore } from "@/stores/snackbar";
import { useAuthStore } from '@/stores/authStore'
import CaptchaWidget from '@/components/CaptchaWidget.vue'
import api from '@/client/api'

export default {
    components: { CaptchaWidget },
    data() {
        return {
            selectedSubject: null,
            message: '',
            email: '',
            altchaPayload: null,
            subjects: [
                'Account Issues',
                'Data Privacy',
                'Bug Report',
                'General Inquiry',
                'Feedback',
                'Support Request',
                'Other'
            ]
        };
    },
    mounted() {
        this.email = useAuthStore().user.email ? useAuthStore().user.email : '';
    },
    methods: {
        async sendMessage() {
            if (!this.selectedSubject || !this.message || !this.email) {
                useSnackbarStore().trigger({ message: 'Please fill in all fields before sending your message.', color: 'warning' });
                return;
            }
            if (!this.altchaPayload) {
                useSnackbarStore().trigger({ message: 'Please complete the captcha before sending your message.', color: 'warning' });
                return;
            }
            const response = await api.post('/api/message', { authorId: "ADMIN", subject: this.selectedSubject, message: this.message, userId: this.email, altcha: this.altchaPayload });
            if (response.status === 200) {
                useSnackbarStore().trigger({ message: `Message sent!\nSubject: ${this.selectedSubject}\nEmail: ${this.email}\nMessage: ${this.message}`, color: 'success' });
            } else {
                useSnackbarStore().trigger({ message: 'Failed to send message. Please try again later.', color: 'error' });
            }
            // Reset form fields
            this.$refs.captchaWidget?.reset?.()
            this.selectedSubject = null;
            this.message = '';
            this.altchaPayload = null;
        }
    }
};
</script>