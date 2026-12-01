import { test } from 'node:test'
import assert from 'node:assert/strict'

// Tests for UserProfile.vue, Admin.vue, Review.vue and other pages
// Extracted methods tested in isolation

// UserProfile.vue utility functions

function formatUserEmail(email) {
  if (!email || typeof email !== 'string') return 'N/A'
  return email.trim().toLowerCase()
}

test('formatUserEmail formats valid email', () => {
  const result = formatUserEmail('  USER@EXAMPLE.ORG  ')
  assert.equal(result, 'user@example.org')
})

test('formatUserEmail returns N/A for null', () => {
  assert.equal(formatUserEmail(null), 'N/A')
})

test('formatUserEmail returns N/A for empty string', () => {
  assert.equal(formatUserEmail(''), 'N/A')
})

function calculateUserStatistics(datasets, reviews) {
  return {
    totalDatasets: Array.isArray(datasets) ? datasets.length : 0,
    totalReviews: Array.isArray(reviews) ? reviews.length : 0,
    totalDownloads: Array.isArray(datasets) 
      ? datasets.reduce((sum, d) => sum + (d.downloads || 0), 0)
      : 0,
    averageRating: Array.isArray(reviews)
      ? reviews.length > 0
        ? (reviews.reduce((sum, r) => sum + (r.rating || 0), 0) / reviews.length).toFixed(2)
        : 'N/A'
      : 'N/A'
  }
}

test('calculateUserStatistics counts datasets', () => {
  const datasets = [{ id: '1' }, { id: '2' }]
  const result = calculateUserStatistics(datasets, [])
  assert.equal(result.totalDatasets, 2)
})

test('calculateUserStatistics counts reviews', () => {
  const reviews = [{ id: '1' }, { id: '2' }, { id: '3' }]
  const result = calculateUserStatistics([], reviews)
  assert.equal(result.totalReviews, 3)
})

test('calculateUserStatistics sums downloads', () => {
  const datasets = [
    { downloads: 10 },
    { downloads: 20 },
    { downloads: 5 }
  ]
  const result = calculateUserStatistics(datasets, [])
  assert.equal(result.totalDownloads, 35)
})

test('calculateUserStatistics calculates average rating', () => {
  const reviews = [
    { rating: 5 },
    { rating: 4 },
    { rating: 3 }
  ]
  const result = calculateUserStatistics([], reviews)
  assert.equal(result.averageRating, '4.00')
})

test('calculateUserStatistics handles null arrays', () => {
  const result = calculateUserStatistics(null, null)
  assert.equal(result.totalDatasets, 0)
  assert.equal(result.totalReviews, 0)
})

function validateUserBio(bio) {
  if (!bio || typeof bio !== 'string') return { valid: true, error: null }
  
  const trimmed = bio.trim()
  if (trimmed.length > 1000) return { valid: false, error: 'Bio exceeds maximum length of 1000 characters' }
  
  return { valid: true }
}

test('validateUserBio accepts valid bio', () => {
  const result = validateUserBio('I am a researcher studying climate change.')
  assert.equal(result.valid, true)
})

test('validateUserBio rejects long bio', () => {
  const result = validateUserBio('x'.repeat(1001))
  assert.equal(result.valid, false)
})

test('validateUserBio accepts empty bio', () => {
  const result = validateUserBio('')
  assert.equal(result.valid, true)
})

test('validateUserBio accepts null bio', () => {
  const result = validateUserBio(null)
  assert.equal(result.valid, true)
})

// Admin.vue utility functions

function validateDatasetForApproval(dataset) {
  const errors = []
  
  if (!dataset.title || dataset.title.trim().length === 0) {
    errors.push('Title is required')
  }
  
  if (!dataset.description || dataset.description.trim().length === 0) {
    errors.push('Description is required')
  }
  
  if (!Array.isArray(dataset.keywords) || dataset.keywords.length === 0) {
    errors.push('At least one keyword is required')
  }
  
  if (!dataset.authors || dataset.authors.length === 0) {
    errors.push('At least one author is required')
  }
  
  return {
    valid: errors.length === 0,
    errors
  }
}

test('validateDatasetForApproval approves complete dataset', () => {
  const dataset = {
    title: 'Test Dataset',
    description: 'A test',
    keywords: ['test'],
    authors: [{ id: '1' }]
  }
  
  const result = validateDatasetForApproval(dataset)
  assert.equal(result.valid, true)
  assert.deepEqual(result.errors, [])
})

test('validateDatasetForApproval rejects missing title', () => {
  const dataset = {
    title: '',
    description: 'A test',
    keywords: ['test'],
    authors: [{ id: '1' }]
  }
  
  const result = validateDatasetForApproval(dataset)
  assert.equal(result.valid, false)
  assert.ok(result.errors.some(e => e.includes('Title')))
})

test('validateDatasetForApproval collects multiple errors', () => {
  const dataset = {
    title: '',
    description: '',
    keywords: [],
    authors: []
  }
  
  const result = validateDatasetForApproval(dataset)
  assert.equal(result.valid, false)
  assert.ok(result.errors.length > 1)
})

function getUserRoleLabel(roleCode) {
  const mapping = {
    'ROLE_ADMIN': 'Administrator',
    'ROLE_REVIEWER': 'Reviewer',
    'ROLE_RESEARCHER': 'Researcher',
    'ROLE_AUTHOR': 'Author',
    'ROLE_USER': 'User'
  }
  return mapping[roleCode] || roleCode
}

test('getUserRoleLabel returns admin label', () => {
  assert.equal(getUserRoleLabel('ROLE_ADMIN'), 'Administrator')
})

test('getUserRoleLabel returns reviewer label', () => {
  assert.equal(getUserRoleLabel('ROLE_REVIEWER'), 'Reviewer')
})

test('getUserRoleLabel returns role code for unknown roles', () => {
  assert.equal(getUserRoleLabel('UNKNOWN_ROLE'), 'UNKNOWN_ROLE')
})

function formatAdminStats(stats) {
  if (!stats || typeof stats !== 'object') return null
  
  return {
    totalUsers: stats.users || 0,
    totalDatasets: stats.datasets || 0,
    totalReviews: stats.reviews || 0,
    pendingApprovals: stats.pending || 0,
    percentageApproved: stats.datasets > 0
      ? Math.round((stats.approved / stats.datasets) * 100)
      : 0
  }
}

test('formatAdminStats formats statistics correctly', () => {
  const stats = {
    users: 100,
    datasets: 500,
    reviews: 50,
    pending: 10,
    approved: 480
  }
  
  const result = formatAdminStats(stats)
  assert.equal(result.totalUsers, 100)
  assert.equal(result.totalDatasets, 500)
  assert.equal(result.percentageApproved, 96)
})

test('formatAdminStats handles null stats', () => {
  const result = formatAdminStats(null)
  assert.equal(result, null)
})

test('formatAdminStats calculates percentage correctly', () => {
  const stats = {
    datasets: 100,
    approved: 75
  }
  
  const result = formatAdminStats(stats)
  assert.equal(result.percentageApproved, 75)
})

// Review.vue utility functions

function validateReview(review) {
  const errors = []
  
  if (!review.rating || review.rating < 1 || review.rating > 5) {
    errors.push('Rating must be between 1 and 5')
  }
  
  if (!review.comment || review.comment.trim().length === 0) {
    errors.push('Review comment is required')
  }
  
  if (review.comment && review.comment.length > 5000) {
    errors.push('Review comment exceeds maximum length')
  }
  
  return {
    valid: errors.length === 0,
    errors
  }
}

test('validateReview accepts valid review', () => {
  const review = {
    rating: 4,
    comment: 'This is a good dataset.'
  }
  
  const result = validateReview(review)
  assert.equal(result.valid, true)
})

test('validateReview rejects invalid rating', () => {
  const review = {
    rating: 6,
    comment: 'Too high'
  }
  
  const result = validateReview(review)
  assert.equal(result.valid, false)
})

test('validateReview rejects missing comment', () => {
  const review = {
    rating: 3,
    comment: ''
  }
  
  const result = validateReview(review)
  assert.equal(result.valid, false)
})

test('validateReview rejects long comment', () => {
  const review = {
    rating: 3,
    comment: 'x'.repeat(5001)
  }
  
  const result = validateReview(review)
  assert.equal(result.valid, false)
})

function formatReviewRating(rating) {
  if (!rating || rating < 1 || rating > 5) return 'Unrated'
  
  const labels = {
    1: '⭐ Poor',
    2: '⭐⭐ Fair',
    3: '⭐⭐⭐ Good',
    4: '⭐⭐⭐⭐ Very Good',
    5: '⭐⭐⭐⭐⭐ Excellent'
  }
  
  return labels[rating] || 'Unrated'
}

test('formatReviewRating formats 5-star rating', () => {
  const result = formatReviewRating(5)
  assert.ok(result.includes('Excellent'))
})

test('formatReviewRating formats 1-star rating', () => {
  const result = formatReviewRating(1)
  assert.ok(result.includes('Poor'))
})

test('formatReviewRating returns unrated for invalid rating', () => {
  assert.equal(formatReviewRating(0), 'Unrated')
  assert.equal(formatReviewRating(6), 'Unrated')
  assert.equal(formatReviewRating(null), 'Unrated')
})

function calculateReviewAccuracy(reviews) {
  if (!Array.isArray(reviews) || reviews.length === 0) return 0
  
  const totalRatings = reviews.reduce((sum, r) => sum + (r.rating || 0), 0)
  const averageRating = totalRatings / reviews.length
  
  return parseFloat((averageRating / 5 * 100).toFixed(2))
}

test('calculateReviewAccuracy calculates percentage', () => {
  const reviews = [
    { rating: 5 },
    { rating: 5 },
    { rating: 5 }
  ]
  
  const result = calculateReviewAccuracy(reviews)
  assert.equal(result, 100)
})

test('calculateReviewAccuracy handles mixed ratings', () => {
  const reviews = [
    { rating: 5 },
    { rating: 3 }
  ]
  
  const result = calculateReviewAccuracy(reviews)
  assert.equal(result, 80)
})

test('calculateReviewAccuracy returns 0 for empty reviews', () => {
  const result = calculateReviewAccuracy([])
  assert.equal(result, 0)
})

// DatasetFormPage.vue utility functions

function validateDatasetForm(formData) {
  const errors = {}
  
  if (!formData.title || formData.title.trim().length === 0) {
    errors.title = 'Title is required'
  }
  
  if (!formData.description || formData.description.trim().length === 0) {
    errors.description = 'Description is required'
  }
  
  if (!Array.isArray(formData.keywords) || formData.keywords.length === 0) {
    errors.keywords = 'At least one keyword is required'
  }
  
  if (!formData.license) {
    errors.license = 'License is required'
  }
  
  if (!formData.accessType) {
    errors.accessType = 'Access type is required'
  }
  
  return {
    valid: Object.keys(errors).length === 0,
    errors
  }
}

test('validateDatasetForm validates complete form', () => {
  const form = {
    title: 'Dataset',
    description: 'Desc',
    keywords: ['test'],
    license: 'CC-BY',
    accessType: 'Open'
  }
  
  const result = validateDatasetForm(form)
  assert.equal(result.valid, true)
})

test('validateDatasetForm tracks field errors', () => {
  const form = {
    title: '',
    description: '',
    keywords: [],
    license: null,
    accessType: null
  }
  
  const result = validateDatasetForm(form)
  assert.equal(result.valid, false)
  assert.ok('title' in result.errors)
  assert.ok('description' in result.errors)
  assert.ok('keywords' in result.errors)
})

function calculateFormProgress(formData) {
  const fields = ['title', 'description', 'keywords', 'license', 'accessType', 'authors']
  let completed = 0
  
  for (const field of fields) {
    const value = formData[field]
    if (value && (typeof value === 'string' ? value.trim().length > 0 : Array.isArray(value) ? value.length > 0 : true)) {
      completed++
    }
  }
  
  return Math.round((completed / fields.length) * 100)
}

test('calculateFormProgress calculates percentage', () => {
  const form = {
    title: 'Test',
    description: 'Desc',
    keywords: ['test'],
    license: null,
    accessType: null,
    authors: []
  }
  
  const result = calculateFormProgress(form)
  assert.equal(result, 50)
})

test('calculateFormProgress returns 100 for complete form', () => {
  const form = {
    title: 'Test',
    description: 'Desc',
    keywords: ['test'],
    license: 'CC-BY',
    accessType: 'Open',
    authors: [{ id: '1' }]
  }
  
  const result = calculateFormProgress(form)
  assert.equal(result, 100)
})

test('calculateFormProgress returns 0 for empty form', () => {
  const form = {
    title: '',
    description: '',
    keywords: [],
    license: null,
    accessType: null,
    authors: []
  }
  
  const result = calculateFormProgress(form)
  assert.equal(result, 0)
})

// Login.vue utility functions

function validateEmail(email) {
  if (!email || typeof email !== 'string') return false
  
  const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
  return emailRegex.test(email.trim())
}

test('validateEmail accepts valid email', () => {
  assert.equal(validateEmail('user@example.org'), true)
})

test('validateEmail rejects invalid email', () => {
  assert.equal(validateEmail('invalid-email'), false)
})

test('validateEmail rejects null email', () => {
  assert.equal(validateEmail(null), false)
})

test('validateEmail handles whitespace', () => {
  assert.equal(validateEmail('  user@example.org  '), true)
})

function validatePassword(password) {
  if (!password || typeof password !== 'string') {
    return { valid: false, error: 'Password is required' }
  }
  
  if (password.length < 8) {
    return { valid: false, error: 'Password must be at least 8 characters' }
  }
  
  if (!/[A-Z]/.test(password)) {
    return { valid: false, error: 'Password must contain uppercase letter' }
  }
  
  if (!/[a-z]/.test(password)) {
    return { valid: false, error: 'Password must contain lowercase letter' }
  }
  
  if (!/[0-9]/.test(password)) {
    return { valid: false, error: 'Password must contain number' }
  }
  
  return { valid: true }
}

test('validatePassword accepts strong password', () => {
  const result = validatePassword('SecurePass123')
  assert.equal(result.valid, true)
})

test('validatePassword rejects short password', () => {
  const result = validatePassword('Pass1')
  assert.equal(result.valid, false)
})

test('validatePassword rejects password without uppercase', () => {
  const result = validatePassword('securepass123')
  assert.equal(result.valid, false)
})

test('validatePassword rejects password without number', () => {
  const result = validatePassword('SecurePass')
  assert.equal(result.valid, false)
})

test('validatePassword rejects null password', () => {
  const result = validatePassword(null)
  assert.equal(result.valid, false)
})
