/**
 * Dataset-related dropdown lists and constants
 * Contains predefined options for dataset metadata fields
 */

/**
 * Supported languages for dataset descriptions
 */
export const languages = [
  'English',
  'French',
  'Spanish',
  'German',
  'Italian',
  'Portuguese',
  'Dutch',
  'Russian',
  'Chinese',
  'Japanese'
]

/**
 * Creative Commons license types for dataset usage rights
 */
export const licenses = [
  'Creative Commons zero Universal',
  'Creative Commons Attribution Alone',
  'Creative Commons Attribution + ShareAlike',
  'Creative Commons Attribution + NonCommercial',
  'Creative Commons Attribution + NoDerivatives',
  'Creative Commons Attribution + NonCommercial + ShareAlike',
  'Creative Commons Attribution + NonCommercial + NoDerivatives'
]

/**
 * Contributor type for datacite registration
 */
export const contributorType = [
  'Operator',
  'Referent',
  'Analyst',
  'Other'
]

/**
 * Dataset access levels
 */
export const accessTypes = [
  'Open',
  'Closed',
  'Embargo'
]

/**
 * Geographic coordinate reference systems
 * Used for specifying spatial data projections
 */
export const coordinateReferenceSystems = [
  'WGS84 Greenwich',
]

/**
 * Abbreviations and their explanations for scientific identifiers
 * Used for help dialogs and tooltips
 */
export const abbreviations = {
  ORCID: {
    label: 'ORCID',
    abbreviation: 'ORCID',
    explanation: 'Open Researcher and Contributor ID is a persistent digital identifier for researchers that distinguishes you from every other researcher. It uniquely identifies you and connects you to your research work.',
    example: '0000-0002-1825-0097'
  },
  IGSN: {
    label: 'IGSN',
    abbreviation: 'IGSN',
    explanation: 'International Geo Sample Number is a unique identifier for physical samples used in geoscience research. It allows samples to be tracked and referenced globally across different institutions and publications.',
    example: '10.60510/ICDP5054EEW1001'
  },
  SWHID: {
    label: 'SWHID',
    abbreviation: 'SWHID',
    explanation: 'Software Heritage Persistent Identifier is a unique identifier for software projects, source code, and algorithms archived in the Software Heritage repository. It ensures long-term access to your research software.',
    example: 'swh:1:cnt:1a23b4c18326621ccdd70f5ea66c2e2ac236ad8b;lines=9-15'
  },
  RAiD: {
    label: 'RAiD',
    abbreviation: 'RAiD',
    explanation: 'Research Activity Identifier is a unique identifier for research activities. It allows you to link your datasets to specific research activities, projects, or experiments, providing context and traceability for your research outputs.',
    example: '10.11148/1234567890ABC'
  },
  PIDINST: {
    label: 'PIDINST',
    abbreviation: 'PIDINST',
    explanation: 'Persistent Identifier for Instruments is a unique identifier for scientific instruments and equipment used in research. It enables proper attribution and discovery of the instruments used in your datasets.',
    example: '21.T11148/1234567890ABC'
  },
  GRANTID: {
    label: 'GRANTID',
    abbreviation: 'GRANTID',
    explanation: 'Grant ID identifies the research funding or grant that supported your research project. It connects your dataset to the funding organization and research project.',
    example: 'ANR-21-ABC-0001'
  }
}

/**
 * Tutorials metadata for the Tutorials page
 * Each tutorial has a title, description, image, and required role for access
 * Used to dynamically generate the list of tutorials available to users based on their roles
 */
export const tutorials = [
  {
      title: "Start a Search",
      description: "Learn what type of searches you can perform on ORDaR and how to do it.",
      image: "/thumbnails/1.jpg",
      role: "ROLE_USER"
  },
  {
      title: "Go through the results of a search",
      description: "Learn about the different options available when browsing search results.",
      image: "/thumbnails/2.jpg",
      role: "ROLE_USER"
  },
  {
      title: "Create a Dataset",
      description: "Learn how to create and upload a dataset on ORDaR.",
      image: "/thumbnails/3.jpg",
      role: "ROLE_RESEARCHER"
  },
  {
      title: "Manage your account",
      description: "A quick guide about how to edit your account information and manage your subscriptions.",
      image: "/thumbnails/4.jpg",
      role: "ROLE_RESEARCHER"
  },
  {
      title: "Manage Your Datasets",
      description: "Everything you need to know about managing your datasets on ORDaR.",
      image: "/thumbnails/5.jpg",
      role: "ROLE_RESEARCHER"
  },
  {
      title: "Look at a dataset",
      description: "A guide about the different fonctionnalities of the dataset visualization page.",
      image: "/thumbnails/6.jpg",
      role: "ROLE_USER"
  },
  {
      title: "The admin panel",
      description: "A tour of the admin panel and its different functionalities.",
      image: "/thumbnails/7.jpg",
      role: "ROLE_ADMIN"
  },
  {
      title: "The reviews system",
      description: "Learn how to review datasets and manage reviews on ORDaRv2.",
      image: "/thumbnails/8.jpg",
      role: "ROLE_REVIEWER"
  },
  {
      title: "The authors page",
      description: "Everything you need to know about the authors page and its functionalities.",
      image: "/thumbnails/9.jpg",
      role: "ROLE_USER"
  }
]