<template>
  <div>
    <v-fab
      color="primary"
      icon="mdi-robot-outline"
      class="chatbot-open-btn"
      @click="openDialog"
    >
    </v-fab>

    <v-dialog v-model="isOpen" max-width="720" scrollable>
      <v-card class="chatbot-card">
        <v-card-title class="d-flex align-center justify-space-between chatbot-title">
          <span class="text-h6 font-weight-bold">Emilia</span>
          <v-btn icon="mdi-close" variant="text" @click="closeDialog"></v-btn>
        </v-card-title>

        <v-divider></v-divider>

        <v-card-text class="chatbot-messages" ref="messagesContainer">
          <div
            v-for="(message, index) in messages"
            :key="`${message.role}-${index}`"
            class="message-row"
            :class="message.role"
          >
            <div class="message-bubble" v-html="renderContent(message.content)"></div>
          </div>

          <div v-if="isSending" class="message-row assistant">
            <div class="message-bubble loading-bubble">
              <v-progress-circular indeterminate size="16" width="2" class="mr-2"></v-progress-circular>
              Thinking...
            </div>
          </div>
        </v-card-text>

        <v-divider></v-divider>

        <v-card-actions class="chatbot-input-row pa-4">
          <v-text-field
            v-model="draft"
            label="Type your message"
            variant="outlined"
            density="comfortable"
            hide-details
            class="chat-input"
            :disabled="isSending"
            @keyup.enter="sendMessage"
          ></v-text-field>
          <v-btn
            color="primary"
            prepend-icon="mdi-send"
            :loading="isSending"
            :disabled="!draft.trim()"
            @click="sendMessage"
          >
            Send
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </div>
</template>

<script>
import api from '@/client/api'
import { marked } from 'marked'
import DOMPurify from 'dompurify'

// Configure marked once (safe defaults)
marked.setOptions({
  breaks: true,   // treat single line breaks as <br>
  gfm: true,      // GitHub-flavored markdown (tables, strikethrough, etc.)
})

// Explicit allowlist for DOMPurify — don't rely on library defaults.
// This keeps rendering limited to plain markdown output and strips any
// script-execution vectors (inline handlers, <script>, javascript:/data: URIs, etc.)
const SANITIZE_CONFIG = {
  ALLOWED_TAGS: [
    'p', 'br', 'strong', 'em', 'del', 'code', 'pre',
    'ul', 'ol', 'li', 'a', 'blockquote', 'h1', 'h2', 'h3', 'h4',
    'table', 'thead', 'tbody', 'tr', 'th', 'td', 'hr',
  ],
  ALLOWED_ATTR: ['href'],
  ALLOWED_URI_REGEXP: /^(?:https?|mailto):/i, // no javascript:, data:, etc.
  FORBID_ATTR: ['style', 'onerror', 'onclick', 'onload'],
  FORBID_TAGS: ['script', 'style', 'iframe', 'object', 'embed', 'svg'],
}

export default {
  name: 'ChatbotDialog',
  data() {
    return {
      isOpen: false,
      draft: '',
      isSending: false,
      messages: [
        {
          role: 'assistant',
          content: 'Hi! I am the ORDaR assistant. Ask me about datasets, tutorials, account actions, or search tips.',
        },
      ],
    }
  },
  methods: {
    renderContent(content) {
      if (typeof content !== 'string') return ''
      const rawHtml = marked.parse(content)
      return DOMPurify.sanitize(rawHtml, SANITIZE_CONFIG)
    },
    openDialog() {
      this.isOpen = true
      this.$nextTick(() => {
        this.scrollToBottom()
      })
    },
    closeDialog() {
      this.isOpen = false
    },
    async sendMessage() {
      const content = this.draft.trim()
      if (!content || this.isSending) return

      this.messages.push({ role: 'user', content })
      this.draft = ''
      this.isSending = true
      this.scrollToBottom()

      try {
        const assistantReply = await this.fetchAssistantReply(content)
        this.messages.push({ role: 'assistant', content: assistantReply })
      } catch (error) {
        const backendError = error?.response?.data?.error
        const friendlyMessage =
          typeof backendError === 'string' && backendError.trim()
            ? backendError
            : 'I am having trouble answering right now. Please try again in a moment.'
        this.messages.push({
          role: 'assistant',
          content: friendlyMessage,
        })
        console.error('Chatbot error:', error)
      } finally {
        this.isSending = false
        this.$nextTick(() => {
          this.scrollToBottom()
        })
      }
    },
    async fetchAssistantReply(content) {
      const history = this.messages
        .slice(-8)
        .map((message) => ({
          role: message.role,
          content: message.content,
        }))

      const response = await api.post('/api/chatbot', { message: content, history })
      const reply = response?.data?.reply
      if (typeof reply === 'string' && reply.trim()) {
        return reply
      }

      throw new Error('Invalid chatbot response format')
    },
    scrollToBottom() {
      const container = this.$refs.messagesContainer
      if (!container) return
      container.scrollTop = container.scrollHeight
    },
  },
}
</script>

<style scoped>
.chatbot-open-btn {
  position: fixed;
  z-index: 1010 !important;
  bottom: 106px;
  right: 50px;
  text-transform: none;
}

.chatbot-card {
  border-radius: 14px;
}

.chatbot-title {
  background: linear-gradient(90deg, #9db5be, #e7a9aa, #f5bea9, #f9d5a5, #99e5c0);
}

.chatbot-messages {
  min-height: 360px;
  max-height: 52vh;
  overflow-y: auto;
  padding-top: 16px;
  padding-bottom: 16px;
}

.message-row {
  display: flex;
  margin-bottom: 12px;
}

.message-row.user {
  justify-content: flex-end;
}

.message-row.assistant {
  justify-content: flex-start;
}

.message-bubble {
  max-width: min(78%, 560px);
  border-radius: 14px;
  padding: 10px 12px;
  line-height: 1.45;
}

.message-row.user .message-bubble {
  background: rgb(var(--v-theme-primary));
  color: white;
}

.message-row.assistant .message-bubble {
  background: rgba(42, 85, 179, 0.1);
  color: rgba(var(--v-theme-on-surface), 0.9);
}

/* Style the rendered markdown elements inside bubbles */
.message-bubble :deep(p) {
  margin: 0 0 8px 0;
}
.message-bubble :deep(p:last-child) {
  margin-bottom: 0;
}
.message-bubble :deep(ul),
.message-bubble :deep(ol) {
  margin: 4px 0 8px 20px;
  padding: 0;
}
.message-bubble :deep(code) {
  background: rgba(0, 0, 0, 0.08);
  padding: 1px 4px;
  border-radius: 4px;
  font-size: 0.9em;
}
.message-bubble :deep(pre) {
  background: rgba(0, 0, 0, 0.08);
  padding: 8px;
  border-radius: 8px;
  overflow-x: auto;
}
.message-bubble :deep(pre code) {
  background: none;
  padding: 0;
}
.message-bubble :deep(a) {
  color: inherit;
  text-decoration: underline;
}

.loading-bubble {
  display: inline-flex;
  align-items: center;
}

.chatbot-input-row {
  gap: 10px;
}

.chat-input {
  flex: 1;
}

@media (max-width: 600px) {
  .chatbot-messages {
    min-height: 280px;
    max-height: 58vh;
  }

  .chatbot-input-row {
    flex-direction: column;
    align-items: stretch;
  }
}
</style>