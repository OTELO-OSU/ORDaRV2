/**
 * Utility functions and validation rules for the application
 * Contains ORCID authentication configuration and form validation rules
 */

// Environment variables for ORCID authentication
const runtimeConfig =
  (typeof window !== 'undefined' && window.__CONFIG__) || {};

const VUE_HOST = runtimeConfig.API_URL || import.meta.env.VITE_API_URL;
const ORCID_CLIENT_ID = runtimeConfig.VITE_ORCID_CLIENT_ID || import.meta.env.VITE_ORCID_CLIENT_ID;
const ORCID_REDIRECT_URI = `${VUE_HOST}/orcid`;
const ORCID_DOMAIN = runtimeConfig.ORCID_DOMAIN || import.meta.env.VITE_ORCID_DOMAIN;

/**
 * ORCID authentication URL with OAuth parameters
 */
export const ORCID_AUTH_LINK = `https://${ORCID_DOMAIN}/oauth/authorize?client_id=${ORCID_CLIENT_ID}&response_type=code&scope=openid&redirect_uri=${ORCID_REDIRECT_URI}`

/**
 * API host URL from environment variables
 */
export const API_HOST = VUE_HOST

/**
 * Validation rules for form inputs
 * Each rule returns a function that validates input and returns true or an error message
 */
export const rules = {
  /**
   * Validates that input contains only safe characters (alphanumeric, spaces, and common punctuation)
   * Allows accented characters commonly used in French
   */
  safeCharacters: () => (val) => {
    if (!val) return true
    const safePattern = /^[a-zA-Z0-9_\s.,\-()"\'/%:àâäæèéêëìîïòôöœùûüÿñçÀÂÄÆÈÉÊËÌÎÏÒÔÖŒÙÛÜŸÑÇ]+$/
    return safePattern.test(val) || 'Special characters like #, {}, <> are not allowed'
  },

  /**
   * Validates search input by blocking explicitly unsafe characters only.
   * This keeps operators like *, quotes, parentheses, and comma usable across locales.
   */
  safeCharactersforSearch: () => (val) => {
    if (!val) return true
    const forbiddenPattern = /[#{}<>]/
    return !forbiddenPattern.test(val) || 'Special characters like #, {}, <> are not allowed'
  },

  /**
   * Validates dataset file names: no whitespace and only safe filesystem/API chars.
   */
  safeFileName: () => (val) => {
    const filename = String(val || '')
    if (!filename.trim()) return 'A selected file has an empty name.'
    if (/\s/.test(filename)) return `File "${filename}" is not allowed: whitespace is not permitted in file names.`
    const safePattern = /^[A-Za-z0-9._-]+$/
    return safePattern.test(filename) || `File "${filename}" is not allowed: use only letters, numbers, dot (.), underscore (_) and dash (-).`
  },

  date:() =>(val) => {
    if (!val) return true
    const datePattern = /^\d{4}-\d{2}-\d{2}$/ || /^\d{2}-\d{2}-\d{4}$/
    return datePattern.test(val) || 'Date must be in YYYY-MM-DD or DD-MM-YYYY format'
  },
  /**
   * Validates text length against a maximum number of characters.
   */
  maxLength: (limit, label = 'Value') => (val) => {
    if (!val) return true
    return String(val).length <= limit || `${label} must be ${limit} characters or less.`
  },
  /**
   * Validates that a field is not empty
   */
  required: () => (val) => (
    val !== null &&
    val !== undefined &&
    (typeof val === 'string' ? val.trim() !== '' : !!val)
  ) || 'Required field',
  /**
   * Validates email address format
   */
  email: () => (val) => {
    if (!val) return true
    const pattern = /^(?:[a-zA-Z0-9._\-+]+|\*\*\*)@[a-zA-Z0-9.\-]+\.[a-zA-Z0-9.\-]+$/
    return pattern.test(val) || 'Invalid email address'
  },
  /**
   * Validates ORCID iD format (XXXX-XXXX-XXXX-XXXX where X is a digit, last character can be X)
   */
  orcdi:() => (val) => {
    if (!val) return true
    const pattern = /^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/
    return pattern.test(val) || 'Invalid ORCID iD format'
  }, 
  /**
   * Validates password strength (min 8 chars, at least 1 uppercase, 1 lowercase, 1 digit, 1 special char)
   * @param {string} msg - Optional custom error message
   */
  strongPassword:
    (msg = 'Invalid password') =>
    (val) => {
      if (!val) return true
      return /^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[@!%*?&$])[A-Za-z\d@!%*?&$]{8,}$/.test(val) || msg
    },
  /**
   * Validates DOI (Digital Object Identifier) format
   */
  /**
   * Validates DOI (Digital Object Identifier) format
   */
  doiValide: () => (doi) => {
    if (!doi) return true
    const pattern = /^\d{2}\.\d{4,9}\/[-._;()/:A-Z0-9]+$/i
    return pattern.test(doi) || 'Invalid DOI format'
  },
  /**
   * Validates IGSN (International Geo Sample Number) format
   * Optional field - returns true if empty
   */
  igsn: () => (val) => {
    if (!val) return true
    const pattern = /^\d{2}\.\d{5}\/[A-Z0-9.-]{8,32}$/i
    return pattern.test(val) || 'Invalid IGSN format'
  },
  /**
   * Validates SWHID (Software Heritage Identifier) format
   * Optional field - returns true if empty
   */
  swhid: () => (val) => {
    if (!val) return true
    const pattern = /^swh:1:(cnt|dir|rev|rel|snp):[0-9a-f]{40}(;[^\s;=]+=[^\s;]+)*$/i
    return pattern.test(val) || 'Invalid SWHID format'
  },
  /**
   * Validates RAiD (Research Activity Identifier) format
   * Optional field - returns true if empty
   */
  RAiD: () => (val) => {
    if (!val) return true
    const pattern = /^\d{2}\.\d{5}\/[A-Z0-9]{10,}$/i
    return pattern.test(val) || 'Invalid RAiD format'
  },
  /**
   * Validates PIDINST (Persistent Identifier for Instruments) format
   * Optional field - returns true if empty
   */
  pidinst: () => (val) => {
    if (!val) return true
    const pattern = /^\d{2}\.T[0-9A-Z]{5}\/[0-9A-Z-]+$/i
    return pattern.test(val) || 'Invalid PIDINST format'
  },
  /**
   * Validates GRANTID (Grant Identifier) format
   * Optional field - returns true if empty
   */
  grantid: () => (val) => {
    if (!val) return true
    const pattern = /^[A-Z0-9][A-Z0-9._\/-]*$/i
    return pattern.test(val) || 'Invalid GRANTID format'
  },
  /**
   * Validates date format (YYYY-MM-DD)
   * Optional field - returns true if empty
   */
  dateYMD: () => (val) => {
    if (!val) return true
    const pattern = /^\d{4}-\d{2}-\d{2}$/
    return pattern.test(val) || 'Date must be in YYYY-MM-DD format'
  },
  /**
   * Validate only WGS84 Greenwich system
   */
  coordinateSystem: () => (val) => {
    if (!val) return true
    const allowedSystems = ['WGS84 Greenwich']
    return allowedSystems.includes(val) || `Invalid coordinate system. Allowed: ${allowedSystems.join(', ')}`
  },
  /**
   * Validate only values corresponding to wgs greenwich
   */
  latitude: () => (val) => {
    if (!val) return true
    const pattern = /^[-+]?([1-8]?\d(\.\d+)?|90(\.0+)?)$/
    return pattern.test(val) || 'Invalid coordinate format. Must be between -90 and 90.'
  },
  longitude: () => (val) => {
    if (!val) return true
    const pattern = /^[-+]?(180(\.0+)?|((1[0-7]\d)|([1-9]?\d))(\.\d+)?)$/
    return pattern.test(val) || 'Invalid coordinate format. Must be between -180 and 180.'
  }
}