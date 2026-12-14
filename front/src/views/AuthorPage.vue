<template>
    <v-card v-if="id!='null'">
        <v-card-title class="text-h4">
            <div class="author-title d-flex justify-center align-center">
                <v-icon class="me-2">mdi-card-account-details-outline</v-icon>
                <b>{{ author.firstname }} {{ author.name }}</b>
                <v-img
                    v-if="author.reviewerBool"
                    title="This author is also a reviewer"
                    class="reviewer-badge ml-1"
                    width="50"
                    height="50"
                    :src="Rlogo"
                    contain
                />
            </div>
        </v-card-title>
        <v-card-text>
            <v-card variant="flat">
                <v-card-text>
                    <v-row>
                        <v-col cols="12" md="6">
                            <p><b>Affiliation:</b> {{ author.affiliation }}</p>
                            <p><b>Affiliation ROR: </b> 
                                <a v-if="author.affiliationROR!=='-'" :href="author.affiliationROR" target="_blank" rel="noopener">{{ author.affiliationROR }}</a>
                                <span v-else>-</span>
                            </p>
                            <p><b>Scientific Field:</b> {{ author.research_field }}</p>
                        </v-col>
                        <v-col cols="12" md="6" v-if="author.orcid && author.orcid != ''">
                            <div class="d-flex align-center">
                                <b>ORCID profile:</b>
                                <a class="ml-2" :href="'https://orcid.org/' + author.orcid" target="_blank" rel="noopener">
                                    <v-img :src="Ologo" height="18" width="18" maxWidth="18"/>
                                </a>
                            </div>
                            <div class="d-flex align-center">
                                <b>HAL search:</b>
                                <a
                                    class="ml-2"
                                    href="#"
                                    title="Search this author on HAL"
                                    @click.prevent="openHalSearch(author)"
                                >
                                    <v-img :src="Hlogo" height="18" width="18" maxWidth="18" />
                                </a>
                            </div>
                        </v-col>
                        <v-col cols="12" md="6" v-else>
                        </v-col>
                    </v-row>
                </v-card-text>
                <v-card-actions> 
                     <v-row>
                        <v-col cols="12" md="6">
                            <v-btn 
                                color="primary" 
                                variant="tonal" 
                                width="100%" 
                                @click="checkSendingEmail()">
                                Send an email
                            </v-btn>
                        </v-col>
                        <v-col cols="12" md="6" v-if="isLoggedIn">
                            <v-btn v-if="!isSubscribe"
                                variant="tonal" 
                                width="100%" 
                                color="success" 
                                @click="subscribe" 
                                title="Subscribe to get email notification when this user creates a new dataset">
                                Subscribe
                            </v-btn>
                            <v-btn v-else 
                                variant="tonal" 
                                width="100%" 
                                color="warning" 
                                @click="unsubscribe" 
                                title="Unsubscribe from this author's updates">
                                Unsubscribe
                            </v-btn>
                        </v-col>
                        <v-col cols="12" md="6" v-else>
                            <v-card-text class="text-center mb-2">Log in to subscribe to this author's updates</v-card-text> 
                        </v-col>
                    </v-row>
                </v-card-actions>      
            </v-card>
        </v-card-text>
        <v-card variant="outlined">
            <v-card-title class="text-center">
                <v-icon class="mr-2">mdi-database</v-icon>
                Datasets by {{ author.firstname }} {{ author.name }}
            </v-card-title>
            <v-card-text>
                <v-data-table :items="dataset" :headers="headers">
                    <template #item.title="{ item }">
                        {{ item.title.length > 100 ? item.title.slice(0, 100) + '...' : item.title }}
                    </template>
                    <template #item.description="{ item }">
                        {{ item.description.length > 100 ? item.description.slice(0, 100) + '...' : item.description }}
                    </template>
                    <template #item.actions="{ item }">
                        <v-btn
                            size="small"
                            color="primary"
                            variant="outlined"
                            @click="goToDetail(item.doi)"
                            >
                            <v-icon size="small" class="mr-1">mdi-eye</v-icon>
                            </v-btn>
                    </template>
                    <template #item.accessType="{ item }">
                        <v-icon :color="item.accessType !== 'Open' ? item.accessType !== 'Embargo' ? 'error' : 'warning' : 'success'">
                            {{ item.accessType !== 'Open' ? item.accessType !== 'Embargo' ? 'mdi-lock' : 'mdi-lock-open' : 'mdi-lock-open-variant' }}
                        </v-icon>
                    </template>
                    <template #item.sampleDateSort="{ item }">
                        {{ item.sampleDateLabel }}
                    </template>
                    <template #item.createdAtSort="{ item }">
                        {{ item.createdAtLabel }}
                    </template>
                </v-data-table>
            </v-card-text>
        </v-card>

    </v-card>
    <v-card v-else variant="plain">
        <v-card-title class="text-center">This author doesn't have an ordar account.</v-card-title>
    </v-card>

    <!-- Message Dialog -->
    <v-dialog v-model="messageDialog" width="700">
        <v-card>
            <v-card-title class="d-flex justify-center">
                <v-icon class="mr-2">mdi-email</v-icon>
                Send a message to {{ author.firstname }} {{ author.name }}
            </v-card-title>
            <v-divider></v-divider>
            <v-card-text>
                <v-text-field v-model="sendingEmail" label="Your email" hide-details="auto" class="mb-2" :disabled="grayedout"></v-text-field>
                <v-text-field v-model="messageSubject" label="Subject" hide-details="auto" class="mb-2"></v-text-field>
                <v-textarea v-model="message" label="Your message" rows="4" hide-details="auto" class="mb-2"></v-textarea>
                <captcha-widget ref="captchaWidget"  v-model="altchaPayload"></captcha-widget>
            </v-card-text>
            <v-divider></v-divider>
            <v-card-actions>
                <v-spacer></v-spacer>
                <v-btn variant="text" @click="messageDialog = false">Cancel</v-btn>
                <v-btn color="primary" @click="sendMessage">Send</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script>
import api from '@/client/api'
import Ologo from '@/assets/orcid-logo.png'
import Hlogo from '@/assets/hal-logo.png'
import reviewLogo from '@/assets/reviewer.png'
import { useSnackbarStore } from "@/stores/snackbar";
import { useAuthStore } from "@/stores/authStore";
import CaptchaWidget from '@/components/CaptchaWidget.vue'

export default {
    name: 'AuthorsPage',
    props: ['id'],
    components: { CaptchaWidget },
    data() {
        return {
            author: {
                id: null,
                firstname: '',
                name: '',
                affiliation: '-',
                affiliationROR: '-',
                research_field: '-',
                orcid: '',
                reviewerBool: false,
            },
            halIdCache: {},
            messageDialog: false,
            dataset: [],
            Hlogo: Hlogo,
            Ologo: Ologo,
            Rlogo: reviewLogo, 
            sendingEmail: '',
            grayedout: false,
            message: '',
            messageSubject: '',
            altchaPayload: null,
            snackbar: useSnackbarStore(),
            headers: [
                { title: 'Title', value: 'title', sortable: true },
                { title: 'Description', value: 'description' },
                { title: 'Author', value: 'author', sortable: true  },
                { title: 'Research Fields', value: 'category', sortable: true  },
                { title: 'Sample dates', value: 'sampleDateSort', sortable: true },
                { title: 'Access Type', value: 'accessType', sortable: true },
                { title: 'Created At', value: 'createdAtSort', sortable: true  },
                { title: 'DOI', value: 'doi', sortable: true  },
                { title: 'Action', value: 'actions', sortable: false }
            ]
        }
    },
    async mounted() {
        try {
            const response = await api.get('/api/authors/getInfoFromId', { params: { id: this.id } })
            const apiAuthor = response?.data?.author || {}
            this.author = {
                id: apiAuthor.id ?? null,
                firstname: apiAuthor.firstname || '',
                name: apiAuthor.name || apiAuthor.lastname || '',
                affiliation: apiAuthor.affiliation || '-',
                affiliationROR: apiAuthor.affiliationROR || '-',
                research_field: this.normalizeScientificDomain(apiAuthor.research_field) || '-',
                orcid: apiAuthor.orcid || '',
                reviewerBool: Boolean(apiAuthor.reviewerBool),
            }

            const datasets = Array.isArray(response?.data?.datasets) ? response.data.datasets : []
            this.dataset = datasets.map((item) => {
                const rawAuthors = item.auteur || item.auteurs || item.authors || item.author
                const sampleDateSort = this.getSampleDateSortTimestamp(item)
                return {
                    ...item,
                    description: item.description || '-',
                    author: this.formatAuthors(rawAuthors),
                    category: this.normalizeScientificDomain(item.category) || '-',
                    sampleDateSort,
                    sampleDateLabel: this.formatSampleDate(item),
                    createdAtSort: this.getTimestamp(item.createdAt),
                    createdAtLabel: this.formatDate(item.createdAt),
                    doi: item.DOI,
                    accessType: item.access_type || '-',
                }
            })
        } catch (error) {
            console.error('Failed to load author page data', error)
            this.dataset = []
        }
    },
    created(){
        this.useAuthStore = useAuthStore()
    },
    computed: {
        isSubscribe() {
            return this.author.id && this.useAuthStore.user.subscription && this.useAuthStore.user.subscription.includes(this.author.id)
        },
        isLoggedIn() {
        return this.useAuthStore.accessToken
        },
    },

    methods: {
        checkSendingEmail() {
            const email = this.useAuthStore.user?.email

            if (email) {
                this.sendingEmail = email
                this.grayedout = true      // really logged in → locked
            } else {
                this.sendingEmail = ''
                this.grayedout = false     // guest → editable
            }
            this.messageDialog = true
        },
        async subscribe() {
            const response = await api.post('/api/subscription/subscribe/author', { authorId: this.author.id})
            if (response.status === 200) {
                await this.useAuthStore.refreshUserFromApi()
                this.snackbar.trigger({ message: 'Subscribed to author updates!', color : 'success' })
            } else {
                this.snackbar.trigger({ message: 'Failed to subscribe. Please try again later.', color: 'error' })
            }
        },
        async unsubscribe() {
            const response = await api.delete('/api/subscription/unsubscribe/author', { data: { authorId: this.author.id } })
            if (response.status === 200) {
                await this.useAuthStore.refreshUserFromApi()
                this.snackbar.trigger({ message: 'Unsubscribed from author updates!', color : 'success' })
            } else {
                this.snackbar.trigger({ message: 'Failed to unsubscribe. Please try again later.', color: 'error' })
            }
        },
        async sendMessage() {
            if (!this.messageSubject.trim() || !this.message.trim()) {
                this.snackbar.trigger({ message: 'Please fill in both subject and message.', color: 'error' })
                return
            }
            if (!this.sendingEmail.trim()) {
                this.snackbar.trigger({ message: 'Please provide your email address.', color: 'error' })
                return
            }
            if (!this.altchaPayload) {
                this.snackbar.trigger({ message: 'Please complete the captcha before sending your message.', color: 'error' })
                return
            }
            else{
                const response = await api.post('/api/message', { authorId: this.id, message: this.message, subject: this.messageSubject, userEmail: this.sendingEmail, altcha: this.altchaPayload })
                this.altchaPayload = null
                this.$refs.captchaWidget?.reset?.()
                this.messageDialog = false
                if (response.status === 200) {
                    this.snackbar.trigger({ message: 'Message sent!', color: 'success' })
                } else {
                    this.snackbar.trigger({ message: 'Failed to send message. Please try again later.', color: 'error' })
                }
            }
        },
        goToDetail(doi) {
            if (!doi) return
            this.$router.push({ path: `/data/show/${doi}` })
        },
        normalizeScientificDomain(domain) {
            if (!domain) return '-'
            try {
                // Already an array
                if (Array.isArray(domain)) {
                    return domain.map(d => typeof d === 'string' ? d.trim() : (d && (d.name || d.label) ? (d.name || d.label) : '')).filter(Boolean).join(', ')
                }
                // JSON encoded array string like '["A","B"]'
                if (typeof domain === 'string') {
                    const trimmed = domain.trim()
                    // Try parse JSON
                    if ((trimmed.startsWith('[') && trimmed.endsWith(']')) || (trimmed.startsWith('"[') && trimmed.endsWith(']"'))) {
                        try {
                            const parsed = JSON.parse(trimmed.replace(/^"|"$/g, ''))
                            if (Array.isArray(parsed)) return parsed.map(p => typeof p === 'string' ? p.trim() : (p && (p.name || p.label) ? (p.name || p.label) : '')).filter(Boolean).join(', ')
                        } catch (e) {
                            // fallthrough to sanitize below
                        }
                    }
                    // Remove stray brackets/quotes and join by commas if present
                    const noBrackets = trimmed.replace(/^\[|\]$/g, '').replace(/"/g, '')
                    if (noBrackets.includes(',')) return noBrackets.split(',').map(s => s.trim()).filter(Boolean).join(', ')
                    return noBrackets
                }
                // Object
                if (typeof domain === 'object') {
                    if (domain.name) return domain.name
                    if (domain.label) return domain.label
                    const vals = Object.values(domain).filter(v => typeof v === 'string')
                    return vals.length ? vals.join(', ') : '-'
                }
            } catch (e) {
                return String(domain).replace(/^\[|\]$/g, '').replace(/"/g, '').trim()
            }
            return '-'
        },
        formatInstitution(institution) {
            if (!institution) return '-'

            // If it's a JSON string representing an array or object, try parsing
            if (typeof institution === 'string') {
                const trimmed = institution.trim()
                try {
                    const parsed = JSON.parse(trimmed)
                    return this.formatInstitution(parsed)
                } catch (e) {
                    return trimmed || '-'
                }
            }

            // Array of strings or objects
            if (Array.isArray(institution)) {
                const items = institution.map(inst => {
                    if (!inst) return null
                    if (typeof inst === 'string') return inst.trim()
                    if (typeof inst === 'object') {
                        return inst.name || inst.label || inst.institution || inst.institutionName || inst.orgName || Object.values(inst).find(v => typeof v === 'string') || null
                    }
                    return null
                }).filter(Boolean)
                return items.length ? items.join(', ') : '-'
            }

            // Single object
            if (typeof institution === 'object') {
                return institution.name || institution.label || Object.values(institution).find(v => typeof v === 'string') || '-'
            }

            return '-'
        },
        formatAuthors(rawAuthors) {
            if (!rawAuthors) return '-'

            if (Array.isArray(rawAuthors)) {
                const formatted = rawAuthors
                    .map((author) => {
                        if (!author) return null
                        if (typeof author === 'string') return author.trim()
                        const firstName = author.firstname || author.firstName || ''
                        const lastName = author.lastname || author.lastName || author.name || ''
                        const baseName = `${firstName} ${lastName}`.trim()
                        return baseName || null
                    })
                    .filter(Boolean)

                if (formatted.length > 3) {
                    return formatted.slice(0, 3).join(', ')+"..."
                }
                else{
                    return formatted.length > 0 ? formatted.join(', ') : '-'
                }
            }

            if (typeof rawAuthors === 'string') return rawAuthors || '-'

            if (typeof rawAuthors === 'object') {
                const firstName = rawAuthors.firstname || rawAuthors.firstName || ''
                const lastName = rawAuthors.lastname || rawAuthors.lastName || rawAuthors.name || ''
                const baseName = `${firstName} ${lastName}`.trim()
                return baseName || '-'
            }

            return '-'
        },

        formatDate(dateStr) {
            if (!dateStr) return '-'
            try {
                const d = new Date(dateStr)
                if (isNaN(d.getTime())) return '-'
                return d.toLocaleDateString()
            } catch (e) {
                return '-'
            }
        },

        getTimestamp(value) {
            if (!value) return 0
            const d = new Date(value)
            return Number.isNaN(d.getTime()) ? 0 : d.getTime()
        },

        getSampleDateSortTimestamp(item) {
            const candidateDates = []

            const collectDates = (value) => {
                if (!value) return
                if (Array.isArray(value)) {
                    value.forEach(collectDates)
                    return
                }
                if (typeof value === 'object') {
                    collectDates(value.sampleDate)
                    collectDates(value.date)
                    collectDates(value.start)
                    collectDates(value.end)
                    return
                }

                const timestamp = this.getTimestamp(value)
                if (timestamp > 0) candidateDates.push(timestamp)
            }

            collectDates(item.sampleDate)
            collectDates(item.samplePeriods)

            if (candidateDates.length === 0) return 0
            return Math.min(...candidateDates)
        },

        formatSampleDate(item) {
            const normalizeDateValues = (value) => {
                if (Array.isArray(value)) {
                    return value
                        .map(entry => {
                            if (!entry) return null
                            if (typeof entry === 'string' || typeof entry === 'number') return entry
                            if (typeof entry === 'object') {
                                return entry.sampleDate || entry.start || entry.end || null
                            }
                            return null
                        })
                        .filter(Boolean)
                }

                if (!value) return []

                if (typeof value === 'object') {
                    const singleValue = value.sampleDate || value.date
                    return singleValue ? [singleValue] : []
                }

                return [value]
            }

            const normalizeSamplePeriodRanges = (value) => {
                if (Array.isArray(value)) {
                    return value
                    .map((entry) => {
                        if (!entry || typeof entry !== 'object') return null
                        const start = entry.start
                        const end = entry.end
                        return start || end ? { start, end } : null
                    })
                    .filter(Boolean)
                }

                if (!value || typeof value !== 'object') return []

                const start = value.start
                const end = value.end
                return start || end ? [{ start, end }] : []
            }

            // Prefer explicit sampleDate, including array values
            const sampleDates = normalizeDateValues(item.sampleDate)
            if (sampleDates.length > 3) {
                return sampleDates.map(date => this.formatDate(date)).slice(0,3).join(', ')+"..."
            }
            else if (sampleDates.length > 0) {
                return sampleDates.map(date => this.formatDate(date)).join(', ')
            }

            // Range, including array values
            const periodRanges = normalizeSamplePeriodRanges(item.samplePeriods)
            if (periodRanges.length > 0) {
                const rows = periodRanges
                    .map(({ start, end }) => {
                        if (start && end) return `${this.formatDate(start)} to ${this.formatDate(end)}`
                        if (start) return this.formatDate(start)
                        if (end) return this.formatDate(end)
                        return null
                    })
                    .filter(Boolean)

                if (rows.length > 3) {
                    return rows.slice(0,3).join(', ')+"..."
                }
                else if (rows.length > 0) {
                    return rows.join(', ')
                }
            }

            return '-'
        },

        async openHalSearch(author) {
            if (!author.orcid) this.snackbar.trigger({ message: 'This author does not have an ORCID ID.', color: 'error' })

            try {
                // Open the tab immediately: browsers block window.open after an await
                const win = window.open('about:blank', '_blank')

                const response = await api.get('/api/authors/getHalIdFromOrcid', { params: { orcid: author.orcid, firstname: author.firstname, lastname: author.name } })
                if (response.status !== 200) this.snackbar.trigger({ message: 'Failed to retrieve HAL ID. Please try again later.', color: 'error' })
                else{
                    const found = response.data?.authId || null
                    let filter = null
                    if (found) {
                        filter = 'authIdHal_i=' + encodeURIComponent(found)
                        win.location.href = `https://hal.science/search/index/?q=*&${filter}`
                    }
                    else{
                        this.snackbar.trigger({ message: 'Could not find a HAL identifier for this author from their ORCID.', color: 'error' })
                    }
                }
            } catch (e) {
                console.error(e)
                this.snackbar.trigger({ message: 'Failed to retrieve HAL ID. Please try again later.', color: 'error' })
                win?.close()
                alert('Could not find a HAL identifier for this author from their ORCID.')
            }
        },
    }
}

</script>

<style scoped>
.author-title {
    text-align: center;
}

.reviewer-badge {
    flex: 0 0 auto;
}
</style>