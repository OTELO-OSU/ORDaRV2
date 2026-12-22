<?php
namespace App\Controller;

use App\Entity\User;
use App\Entity\DatasetViewStat;
use App\Entity\Dataset;
use App\Entity\DatasetVersioning;
use App\Entity\DatasetDeactivated;
use App\Repository\DatasetRepository;
use App\Repository\DatasetTokenAccessRepository;
use App\Repository\UserRepository;
use App\Service\DataSetService;
use App\Service\MailService;
use App\Service\SearchService;
use App\Service\AltchaService;
use App\Security\Voter\DatasetVoter;
use App\Exception\BadRequestException;
use App\Exception\InternalErrorException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\RateLimitGuard;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Exception;
use RuntimeException;

/**
 * DataSetController - Handles dataset retrieval, submission, drafts, versioning, and file management
 *
 * Dataset CRUD Methods:
 * - show()                        : GET /api/data/show/{doi}               - Retrieve dataset details with full metadata                           - request: {draft,user} // draft = true or false and user = user id
 * - addDataset()                  : POST|OPTIONS /api/addDataset           - Submit a new published dataset                                        - request: {formData}
 * - addDraft()                    : POST|OPTIONS /api/addDraft             - Submit a new draft dataset                                            - request: {formData}
 * - updateDataset()               : POST|OPTIONS /api/updateDataset        - Add a new version to an existing dataset                              - request: {formData}
 * - updateDraft()                 : POST|OPTIONS /api/updateDraft/{submit} - Update an existing draft                                              - request: {formData} // submit = "true" to publish, otherwise saves as draft
 * - deleteRequest()               : POST /api/data/delete-request/{id}     - Request dataset deletion (sends notification)                         - request: {email, message}
 * - delete()                      : POST /api/data/delete/{id}             - Delete a dataset (permission checked for the dataset)                  - request: {}
 * - deleteDraft()                 : POST /api/data/delete-draft/{id}       - Delete a draft dataset (author/admin permission checked)              - request: {}
 * - dbModify()                    : POST /api/data/db-modify               - Modify a single metadata field (accessType/license)                   - request: {id,key,value,?embargoDate} // key = 'accessType'/'license' embargoDate needed for accessType
 * - syncStatus()                  : GET /datasets/{doi}/sync-status       - Fetch the synchronization status of a dataset based on its DOI.       - request: {}
 * 
 * File & Export Methods:
 * - downloadFile()                : GET|OPTIONS /api/data/download/        - Stream a stored dataset file                                          - request: {fileName,?user,?dataset,?download} // download = true or false, if true records a download for the user and dataset, user = user id, dataset = dataset id
 * - getXML()                      : GET /api/data/getXML                   - Generate and return DataCite XML metadata                             - request: {id} // id = dataset id
 * - getDublincore()               : GET /api/data/getDublinCore            - Generate and return Dublin Core XML metadata                          - request: {id} // id = dataset id
 *
 * Review Methods (Require ROLE_REVIEWER):
 * - review()                      : POST|OPTIONS /api/data/review/{id}     - Submit a review decision for a dataset                                - request: {status,message,reviewer} // status = true/false, reviewer = reviewer email
 * - fetchReview()                 : GET|OPTIONS /api/data/fetchreview      - Fetch datasets assigned for the authenticated reviewer/admin         - query: {page, pageSize, ?reviewed}
 * - fetchReviewDetails()          : GET|OPTIONS /api/data/details/{id}     - Fetch review fields and files for one dataset                        - request: {}
 * 
 * Statistics Methods:
 * - generalStats()                : GET  /api/data/stats/{id}              - Retrieve general statistics for a dataset                             - request: {/}
 * - viewStatsUpdate()             : POST /api/stats/views                  - Update dataset view statistics                                        - request: {datasetId, user} // user = user id
 * 
 * Access Control:
 * - requestOpenAccess()           : POST /api/data/requestOpenAccess       - Request open access to a dataset (sends notification to authors)      - JSON: {datasetId, ?message, altcha, ?userEmail, ?userFullName}
 * - grantAccess()                 : POST /api/data/grantAccess             - Grant access to a dataset for a specific user                         - request: {datasetDoi, user} // user = user asking for access id
 * - getAccessList()               : GET  /api/data/getUsersWithAccess      - List users currently granted access to a dataset                      - request: {datasetId}
 * - revokeAccess()                : POST /api/data/revokeAccess            - Revoke access for a specific user on a dataset                        - request: {datasetId, user} // user = user id
 * - createToken()                 : POST /api/data/createAccessToken/{id}  - Create an access token for a dataset                                  - JSON: {tokenName}
 * 
 * Author Management:
 * - addAuthor()                   : POST /api/data/addAuthor               - Add an existing user as author on a dataset                           - JSON: {datasetDoi, userId}
 * - addAuthorRequest()            : POST /api/data/addAuthorRequest        - Request author addition by email/message workflow                     - request: {datasetId, userId, message}
 * - isAuthor()                    : GET  /api/data/isAuthor                - Check if a user is an author on a dataset                             - request: {datasetId, userId}
 * 
 * Private Methods:
 * - makeFilesMeta()               : Build file metadata array from uploaded file objects
 * - getIdFromMail()               : Retrieve a user's ID based on their email address
 * - setViews()                    : Update the view count for a dataset when accessed by a user
 * - getViews()                    : Retrieve the view count for a dataset
 * - setDownloads()                : Update the download count for a file of a dataset when accessed by a user
 * - getDownloads()                : Retrieve the download count for a dataset per file
 *
 * Features:
 *  Create published datasets and drafts (multipart/form-data + JSON fields)
 *  Add new dataset versions and update existing drafts
 *  File upload handling and storage; preserves original and stored filenames
 *  Delegates metadata normalization and embedding generation to DataSetService
 *  Duplicate detection flows (title/filename) handled by service and draft fallback
 *  DataCite XML and Dublin Core XML export generation
 *  Review workflow with reviewer role access control
 *  CORS preflight handling and detailed error responses
 *  Statistics tracking for views and downloads, with user-level granularity
 *  Access control for requesting and granting dataset access, with email notifications
 *  Access revocation and access-list retrieval for restricted datasets
 *
 * Security:
 *  Endpoints require ROLE_VERIFIED (or ROLE_ADMIN / ROLE_REVIEWER where applicable)
 *  OPTIONS preflight handled without authentication to support browsers
 */
final class DataSetController extends AbstractController
{

    public function __construct(
        private DatasetRepository $datasetRepository,
        private UserRepository $userRepository,
        private DataSetService $datasetService,
        private SearchService $searchService,
        private LoggerInterface $logger,
        private MailService $mailService,
        private EntityManagerInterface $entityManager,
        private RateLimitGuard $rateLimitGuard,
        private RateLimiterFactory $IpLimiter,
        private RateLimiterFactory $mailLimiter,
        private AltchaService $altchaService

    ) {
    }

    /**
     * Build a serializable metadata array for UploadedFile instances.
     * Keeps the original UploadedFile objects intact for service processing.
     *
     * @param array $files
     * @return array
     */
    private function makeFilesMeta(array $files): array
    {
        $meta = [];
        foreach ($files as $f) {
            if ($f instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
                $meta[] = [
                    'originalName' => $f->getClientOriginalName(),
                    'mime' => $f->getClientMimeType(),
                    'size' => $f->getSize(),
                    'tmpPath' => $f->getPathname(),
                ];
            } else {
                $meta[] = $f;
            }
        }
        return $meta;
    }

    /**
     * Retrieve dataset details by ID.
     *
     * @param string $doi Dataset identifier
     * @return Response JSON response with dataset details and metadata
     */
    #[Route('/api/data/show/{doi}', methods: ['GET', 'PARAMS'])]
    public function show(String $doi, Request $request): Response
    {
        $currentUser = $this->getUser();
        $currentUserId = $currentUser instanceof User ? $currentUser->getId() : null;

        if (!$request->query->get('draft')){
            $this->logger->error('Missing required query parameter: draft for dataset retrieval from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }
        if (str_contains($request->query->get('draft'), "true")) {
            $fullDoi = $doi;
        } else {
            $fullDoi = str_replace(',', '/', $doi);
        }

        // Use Elasticsearch (via SearchService) to find dataset by DOI
        $dataset = $this->searchService->findByDoi($fullDoi);
        if (gettype($dataset) === 'string') {
            // If dataset not found, search in deactivated datasets (Datasetdeactivated) table
            $deactivatedDataset = $this->entityManager->getRepository(DatasetDeactivated::class)->findOneBy(['DOI' => $fullDoi]);
            if ($deactivatedDataset) {
                return $this->json([
                    'message' => 'Dataset has been deactivated.',
                    'doi' => $fullDoi,
                ], Response::HTTP_GONE);
            }
            else{
                $this->logger->error('Dataset not found for DOI: draft=' . $request->query->get('draft') . ' (searched with full DOI: ' . $fullDoi . ') from IP: ' . $request->getClientIp());
                throw $this->createNotFoundException();
            }    
        }

        // Build download URL path for each saved file (client can request the download endpoint)
        $enrichedDocs = [];
        foreach ($dataset->getDoc() as $entry) {
            $enriched = $entry;
            if (!empty($entry['saved'])) {
                $savedName = $entry['saved'];
                $enriched['download_url'] = rawurlencode($savedName);

                // Include file size without exposing the server path.
                $filePath = rtrim($this->getParameter('kernel.project_dir') . '/../uploads/' . $dataset->getDoi(), DIRECTORY_SEPARATOR)
                    . DIRECTORY_SEPARATOR . $savedName;
                if ($filePath && is_file($filePath) && is_readable($filePath)) {
                    $enriched['size'] = filesize($filePath);
                } else {
                    $enriched['missing_file'] = true;
                }
            }
            $enrichedDocs[] = $enriched;
        }

        $userId = $currentUserId ? $currentUserId : $request->query->get('user'); // Use query param if user not authenticated

        // Don't count views for draft since only the author can see it
        if ($dataset->getVersion() !== "v0"){
            $this->setViews($dataset, $userId);
        }

        $tokenAccess = false;
        $rawToken = $request->query->get('token');
        if (is_string($rawToken) && $rawToken !== '') {
            $tokenAccess = $this->datasetService->checkTokenAccess($dataset->getId(), $rawToken);
        }

        $userPermitted = false;
        if ($currentUserId){
            $userPermitted = $this->isGranted(DatasetVoter::VIEW, $dataset) || $tokenAccess;
        }
        else{
            $userPermitted = $tokenAccess;
        }

        $metadata = $dataset->getMetadata();
        $authors = array_map(function($auteur) {
            return [
                'firstname' => $auteur['firstname'] ?? null,
                'lastname' => $auteur['lastname'] ?? null,
                'orcid' => $auteur['orcid'] ?? null,
                'institution' => $auteur['institution'] ?? null,
                'id' => $this->getIdFromMail($auteur['email'] ?? null )
            ];
        }, $metadata['auteur'] ?? []);
        $metadata['auteur'] = $authors;
        if (isset($metadata['contributors']) && is_array($metadata['contributors'])) {
            $metadata['contributors'] = array_map(function (array $contributor): array {
                $contributor['id'] = $this->getIdFromMail($contributor['email'] ?? null);
                unset($contributor['email']);
                return $contributor;
            }, $metadata['contributors']);
        }

        $viewCount = $this->getViews($dataset);
        $downloadsCount = $this->getDownloads($dataset);
        // Archived versions are addressed by the id they had as a Dataset, so ids never collide across tables
        $publicId = $dataset instanceof DatasetVersioning ? $dataset->getOriginalId() : $dataset->getId();

        if ($this->isGranted(DatasetVoter::ACCESS_MANAGE, $dataset) && $userPermitted) {
             return $this->json([
                    'dataset' => [
                        'id' => $publicId,
                        'date' => $dataset->getCreatedAt(),
                        'updatedAt' => $dataset->getUpdatedAt(),
                        'doi' => $dataset->getDoi(),
                        'categories' => $dataset->getCategories()->map(fn($c) => $c->getName())->toArray(),
                        'version' => $dataset->getVersion(),
                        'reviewed' => $dataset->isReviewed(),
                        'accessList' => $dataset->getAccessList(),
                        'authors' => $dataset->getUsers()->map(fn($user) => [
                            'id' => $user->getId(),
                        ])->toArray(),
                    ],
                    'metadata' => $metadata,
                    'doc' => $enrichedDocs,
                    'views' => $viewCount,
                    'downloads' => $downloadsCount
                ]);
        }

        if(isset($metadata['accessType']) && $metadata['accessType'] !== 'Open' && !$userPermitted){                
            return $this->json([
                'dataset' => [
                    'id' => $publicId,
                    'date' => $dataset->getCreatedAt(),
                    'updatedAt' => $dataset->getUpdatedAt(),
                    'doi' => $dataset->getDoi(),
                    'categories' => $dataset->getCategories()->map(fn($c) => $c->getName())->toArray(),
                    'version' => $dataset->getVersion(),
                    'reviewed' => $dataset->isReviewed(),
                    'authors' => $dataset->getUsers()->map(fn($user) => [
                        'id' => $user->getId(),
                    ])->toArray(),
                ],
                'metadata' => $metadata,
                'doc' => [],
                'views' => $viewCount,
                'downloads' => $downloadsCount
            ]);
        }
        elseif (isset($metadata['accessType']) && $metadata['accessType'] === 'Open' || $userPermitted){
            return $this->json([
                    'dataset' => [
                        'id' => $publicId,
                        'date' => $dataset->getCreatedAt(),
                        'updatedAt' => $dataset->getUpdatedAt(),
                        'doi' => $dataset->getDoi(),
                        'categories' => $dataset->getCategories()->map(fn($c) => $c->getName())->toArray(),
                        'version' => $dataset->getVersion(),
                        'reviewed' => $dataset->isReviewed(),
                        'userPermitted' => $userPermitted,
                        'authors' => $dataset->getUsers()->map(fn($user) => [
                            'id' => $user->getId(),
                        ])->toArray(),
                    ],
                    'metadata' => $metadata,
                    'doc' => $enrichedDocs,
                    'views' => $viewCount,
                    'downloads' => $downloadsCount
                ]);
        }
        else {
            throw new RuntimeException('Access type and isOpen parameter mismatch for dataset retrieval: accessType=' . $metadata['accessType'] . ' vs isOpen=' . $request->query->get('isOpen'));
        }
    }

    /**
     * Update the view count for a dataset when accessed by a user.
     * 
     * @param Dataset|DatasetVersioning $dataset The dataset being viewed
     * @param int|string $userId The ID of the user viewing the dataset (or token if not authenticated)
     * @return void
     */
    private function setViews(Dataset|DatasetVersioning $dataset, int|string|null $userId): void
    {
        if ($userId === null || $userId === '') {
            return; // No user ID provided, cannot track views
        }

        $viewStat = $dataset->getViewStat();
        if ($viewStat === null) {
            $viewStat = new DatasetViewStat();
            $dataset->setViewStat($viewStat);
            $viewStat->setDatasetId($dataset->getId());
            $this->entityManager->persist($dataset);
            $this->entityManager->flush();
        }

        $userIdList = $viewStat->getUserIdList() ?? [];
        if (!in_array($userId, $userIdList, true)) {
            $userIdList[] = $userId;
            $viewStat->setUserIdList($userIdList);
            $viewCount = count($userIdList);
            $viewStat->setViewCount($viewCount);
            $this->entityManager->persist($viewStat);
            $this->entityManager->flush();
        }
    }

    /**
     * Retrieve the view count for a dataset.
     * 
     * @param Dataset|DatasetVersioning $dataset The dataset for which to retrieve view count
     * @return int The total number of unique views for the dataset
     */
    private function getViews(Dataset|DatasetVersioning $dataset): int
    {
        $viewStat = $dataset->getViewStat();
        return $viewStat ? $viewStat->getViewCount() : 0;
    }

    /**
     * Retrieve the download count for a dataset per file.
     * 
     * @param Dataset|DatasetVersioning $dataset The dataset for which to retrieve download count
     * @return array The list of unique users who have downloaded the dataset
     */
    private function getDownloads(Dataset|DatasetVersioning $dataset): array
    {
        $downloadStat = $dataset->getViewStat();
        return $downloadStat ? $downloadStat->getDownloadCount() ?? [] : [];
    }

    /**
     * Update the download count for a file of a dataset when accessed by a user.
     * 
     * @param Dataset|DatasetVersioning $dataset The dataset being downloaded
     * @param int|string $userId The ID of the user downloading the dataset (or token if not authenticated)
     * @param string $fileName The name of the file being downloaded
     * @return void
     */
    private function setDownloads(Dataset|DatasetVersioning $dataset, int|string $userId, string $fileName): void
    {
        if ($userId === null) {
            return;
        }

        $downloadStat = $dataset->getViewStat();
        if ($downloadStat === null) {
            $downloadStat = new DatasetViewStat();
            $dataset->setViewStat($downloadStat);
            $downloadStat->setDatasetId($dataset->getId());
            $this->entityManager->persist($dataset);
            $this->entityManager->flush();
        }

        $downloads = $downloadStat->getDownloadList() ?? [];
        if (!in_array($userId, $downloads[$fileName] ?? [], true)) {
            $downloads[$fileName][] = $userId;
            $downloadStat->setDownloadList($downloads);
            $downloadStat->setDownloadCount(array_map(fn($v) => is_array($v) ? count($v) : 0, $downloads));
            $this->entityManager->persist($downloadStat);
            $this->entityManager->flush();
        }
    }

    /**
     * Submit a new dataset with metadata, file upload, and category selection.
     * Handles multipart/form-data and JSON fields, and generates embedding vectors.
     *
     * @param Request $request HTTP request containing dataset data and files
     * @return Response JSON response with created dataset info or error
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/addDataset', methods: ['POST', 'OPTIONS'])]
    public function addDataset(Request $request)
    {

        // Handle preflight requests
        if ($request->getMethod() === 'OPTIONS') {
            return new Response('', 200);
        }

        try {
            // Handle multipart/form-data payloads
            $data = $request->request->all();            
            // Get all files - they might be under 'datasetFile' key as an array or individual keys
            $allFiles = [];
            foreach ($request->files as $key => $value) {
                if (is_array($value)) {
                    // Multiple files under same key
                    $allFiles = array_merge($allFiles, $value);
                } else {
                    // Single file
                    $allFiles[] = $value;
                }
            }

            if (empty($data) && empty($allFiles)) {
                $this->logger->error('Empty request data for addDataset endpoint from IP: ' . $request->getClientIp());
                throw new BadRequestException();
            }

            // DOI and creation time are server-controlled values. Do not pass
            // client-supplied values to the service, even when present in a
            // multipart request.
            unset($data['doi'], $data['createdAt']);

            $jsonFields = [
                'methodologyKeywords',
                'methodologyAcronyms',
                'authors',
                'contributors',
                'scientificDomains',
                'institutions',
                'fundings',
                'keywords',
                'earthPortalKeywords',
                'measurements',
                'samplingPoints',
                'additionalFields',
                'samplePeriods',
                'sampleDate',
                'sampleType',
                'citationDoi'
            ];

            foreach ($jsonFields as $field) {
                if (isset($data[$field]) && is_string($data[$field])) {
                    $decoded = json_decode($data[$field], true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $data[$field] = $decoded;
                    }
                }
            }

            $data['datasetFiles'] = $allFiles;
            $data['datasetFilesMeta'] = $this->makeFilesMeta($allFiles);

            // Use DataSetService to create dataset with metadata vector and flush data
            $currentUser = $this->getUser();
            $userId = $currentUser instanceof User ? $currentUser->getId() : null;
            $dataset = $this->datasetService->createDatasetFromData($data, $userId);

            return $this->json([
                'message' => 'Dataset added successfully!',
                'dataset' => [
                    'doi' => $dataset->getDoi(),
                    'createdAt' => $dataset->getCreatedAt()
                ]
            ], Response::HTTP_OK);
        } catch (\Throwable $e) {
            $this->logger->error('Error in addDataset', ['exception' => $e]);
            $message = $e->getMessage();
            if (isset($_ENV['APP_DEBUG']) && ($_ENV['APP_DEBUG'] === '1' || $_ENV['APP_DEBUG'] === 'true' || $_ENV['APP_DEBUG'] === true)) {
                $message .= "\n" . $e->getTraceAsString();
            }
            $this->logger->error('Error in addDataset', ['exception' => $e]);
            throw new InternalErrorException();
        }
    }

    /**
     * Submit a new draft dataset with metadata and files.
     * Handles multipart/form-data and JSON fields, and generates embedding vectors.
     *
     * @param Request $request HTTP request containing draft dataset data and files
     * @return Response JSON response with created draft info or error
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/addDraft', methods: ['POST', 'OPTIONS'])]
    public function addDraft(Request $request): Response
    {

        // Handle preflight requests
        if ($request->getMethod() === 'OPTIONS') {
            return new Response('', 200);
        }

        try {
            // Handle multipart/form-data payloads
            $data = $request->request->all();
            
            // Get all files - they might be under 'datasetFile' key as an array or individual keys
            $allFiles = [];
            foreach ($request->files as $key => $value) {
                if (is_array($value)) {
                    // Multiple files under same key
                    $allFiles = array_merge($allFiles, $value);
                } else {
                    // Single file
                    $allFiles[] = $value;
                }
            }
            
            // Debug: log received files
            // $this->logger->info('Received files count: ' . count($allFiles));
            // foreach ($allFiles as $idx => $file) {
            //     if ($file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
            //         $this->logger->info("File $idx: " . $file->getClientOriginalName() . ' (' . $file->getSize() . ' bytes)');
            //     }
            // }

            if (empty($data) && empty($allFiles)) {
                $this->logger->error('Empty request data for addDraft endpoint from IP: ' . $request->getClientIp());
                throw new BadRequestException();
            }

            $jsonFields = [
                'methodologyKeywords',
                'methodologyAcronyms',
                'authors',
                'contributors',
                'scientificDomains',
                'institutions',
                'fundings',
                'keywords',
                'earthPortalKeywords',
                'measurements',
                'samplingPoints',
                'additionalFields',
                'samplePeriods',
                'sampleDate',
                'sampleType',
                'citationDoi'
            ];

            foreach ($jsonFields as $field) {
                if (isset($data[$field]) && is_string($data[$field])) {
                    $decoded = json_decode($data[$field], true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $data[$field] = $decoded;
                    }
                }
            }

            $data['datasetFiles'] = $allFiles;
            $data['datasetFilesMeta'] = $this->makeFilesMeta($allFiles);

            // Use DataSetService to create dataset with metadata vector and flush data
            $dataset = $this->datasetService->createDraft($data);

            return $this->json([
                'message' => 'Draft added successfully!',
                'dataset' => [
                    'doi' => $dataset->getDoi(),
                    'createdAt' => $dataset->getCreatedAt(),
                    'id' => $dataset->getId()
                ]
            ], Response::HTTP_OK);
        } catch (\Throwable $e) {
            $this->logger->error('Error in addDraft: ', ['exception' => $e]);
            throw new InternalErrorException();
        }
    }

    /**
     * Update an existing dataset by adding a new version.
     * Handles multipart/form-data and JSON fields, and generates embedding vectors.
     *
     * @param Request $request HTTP request containing updated dataset data and files
     * @return Response JSON response with updated dataset info or error
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/updateDataset', methods: ['POST', 'OPTIONS'])]
    public function updateDataset(Request $request): Response
    {
        // Handle preflight requests
        if ($request->getMethod() === 'OPTIONS') {
            return new Response('', 200);
        }
 
        // Make sure the user is the author of the dataset or has admin role before allowing update
        $user = $this->getUser();
        $userId = $user instanceof User ? $user->getId() : null;
        $id = $request->request->get('id');
        $dataset = $this->datasetRepository->find($id);

        if (!$dataset) {
            $this->logger->error('Dataset not found for updateDataset endpoint with ID: ' . $id . ' from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }

        if (!$this->isGranted(DatasetVoter::EDIT, $dataset)) {
            $this->logger->error('Unauthorized update attempt for dataset ID: ' . $id . ' by user ID: ' . $userId . ' from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }

        try {
            // Handle multipart/form-data payloads
            $data = $request->request->all();

            // Collect uploaded files (new files) from the request (could be under 'datasetFile')
            $uploadedFiles = [];
            foreach ($request->files as $value) {
                foreach ((array) $value as $f) {
                    if ($f instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
                        $uploadedFiles[] = $f;
                    }
                }
            }

            $data['datasetFiles'] = $uploadedFiles; // Only real uploaded files
            $data['datasetFileOldList'] = $this->parseKeptFiles($data['datasetFileOldList'] ?? []);

            if (empty($data) && empty($uploadedFiles)) {
                $this->logger->error('Empty request data for updateDataset endpoint from IP: ' . $request->getClientIp());
                throw new BadRequestException();
            }

            $jsonFields = [
                'methodologyKeywords',
                'methodologyAcronyms',
                'authors',
                'contributors',
                'scientificDomains',
                'institutions',
                'fundings',
                'keywords',
                'earthPortalKeywords',
                'measurements',
                'samplingPoints',
                'additionalFields',
                'samplePeriods',
                'sampleDate',
                'sampleType',
                'citationDoi'
            ];

            foreach ($jsonFields as $field) {
                if (isset($data[$field]) && is_string($data[$field])) {
                    $decoded = json_decode($data[$field], true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $data[$field] = $decoded;
                    }
                }
            }
	    
            // Use DataSetService to create dataset with metadata vector and flush data
            // Accept id from form-data or JSON body
            $id = $request->request->get('id');
            if ($id === null) {
                $content = $request->getContent();
                $jsonBody = json_decode($content, true);
                if (json_last_error() === JSON_ERROR_NONE && isset($jsonBody['id'])) {
                    $id = $jsonBody['id'];
                }
            }

            if ($id === null) {
                $this->logger->error('Missing dataset ID for updateDataset endpoint from IP: ' . $request->getClientIp());
                throw new BadRequestException();
            }

            $oldDataset = $this->datasetRepository->find($id);
            if (!$oldDataset) {
                $this->logger->error('Dataset not found for updateDataset endpoint with ID: ' . $id . ' from IP: ' . $request->getClientIp());
                throw $this->createNotFoundException();
            }

            $dataset = $this->datasetService->addVersion($oldDataset, $data, $userId);

            return $this->json([
                'message' => 'Dataset updated successfully!',
                'dataset' => [
                    'doi' => $dataset->getDoi(),
                    'updatedAt' => $dataset->getUpdatedAt(),
                    'id' => $dataset->getId()
                ]
            ], Response::HTTP_OK);
        } catch (\Throwable $e) {
            $this->logger->error('Error in updateDataset', ['exception' => $e]);
            throw new InternalErrorException();
        }
    }

    /**
     * Only keep valid file names from the old files list.
     * Valid names are non-empty strings without directory separators.
     */
    private function parseKeptFiles(mixed $oldFiles): array
    {
        if (is_string($oldFiles)) {
            $oldFiles = json_decode($oldFiles, true);
        }
        if (!is_array($oldFiles)) {
            return [];
        }
        $names = [];
        foreach ($oldFiles as $entry) {
            $name = is_array($entry) ? ($entry['original'] ?? null) : (is_string($entry) ? $entry : null);
            if (is_string($name) && $name !== ''
                && !str_contains($name, '/') && !str_contains($name, '\\')
                && !str_contains($name, "\0") && $name !== '..') {
                $names[$name] = $name;
            }
        }
        return array_values($names);
    }

    /**
     * Update an existing draft dataset, optionally submitting it for publication.
     * Handles multipart/form-data and JSON fields, processes file uploads,
     * and generates embedding vectors.
     *
     * @param Request $request HTTP request containing updated draft data and files
     * @param string  $submit  "true" to publish the draft, otherwise saves as draft
     * @return Response JSON response with updated dataset info or error
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/updateDraft/{submit}', methods: ['POST', 'OPTIONS'])]
    public function updateDraft(Request $request, string $submit): Response
    {
        // Handle preflight requests
        if ($request->getMethod() === 'OPTIONS') {
            return new Response('', 200);
        }

        // Make sure the user is the author of the dataset or has admin role before allowing update
        $user = $this->getUser();
        $userId = $user instanceof User ? $user->getId() : null;
        $id = $request->request->get('id');
        $dataset = $this->datasetRepository->find($id);

        if($dataset === null){
            $this->logger->error('Dataset not found for updateDraft endpoint with ID: ' . $id . ' from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }
        
        if (!$this->isGranted(DatasetVoter::EDIT, $dataset)) {
            $this->logger->error('Unauthorized update attempt for dataset ID: ' . $id . ' by user ID: ' . $userId . ' from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }


        try {
            // Handle multipart/form-data payloads
            $data = $request->request->all();
            
            // Get all files - they might be under 'datasetFile' key as an array or individual keys
            $allFiles = [];
            foreach ($request->files as $key => $value) {
                if (is_array($value)) {
                    // Multiple files under same key
                    $allFiles = array_merge($allFiles, $value);
                } else {
                    // Single file
                    $allFiles[] = $value;
                }
            }
            
            // Debug: log received files
            // $this->logger->info('Received files count: ' . count($allFiles));
            // foreach ($allFiles as $idx => $file) {
            //     if ($file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
            //         $this->logger->info("File $idx: " . $file->getClientOriginalName() . ' (' . $file->getSize() . ' bytes)');
            //     }
            // }

            if (empty($data) && empty($allFiles)) {
                $this->logger->error('Empty request data for updateDraft endpoint from IP: ' . $request->getClientIp());
                throw new BadRequestException();
            }

            $jsonFields = [
                'methodologyKeywords',
                'methodologyAcronyms',
                'authors',
                'contributors',
                'scientificDomains',
                'institutions',
                'fundings',
                'keywords',
                'earthPortalKeywords',
                'measurements',
                'samplingPoints',
                'additionalFields',
                'samplePeriods',
                'sampleDate',
                'sampleType',
                'citationDoi'
            ];

            foreach ($jsonFields as $field) {
                if (isset($data[$field]) && is_string($data[$field])) {
                    $decoded = json_decode($data[$field], true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $data[$field] = $decoded;
                    }
                }
            }

            $data['datasetFiles'] = $allFiles;
            $data['datasetFilesMeta'] = $this->makeFilesMeta($allFiles);

            // Use DataSetService to create dataset with metadata vector and flush data
            // Accept id from form-data or JSON body
            $id = $request->request->get('id');
            if ($id === null) {
                $content = $request->getContent();
                $jsonBody = json_decode($content, true);
                if (json_last_error() === JSON_ERROR_NONE && isset($jsonBody['id'])) {
                    $id = $jsonBody['id'];
                }
            }

            if ($id === null) {
                $this->logger->error('Missing dataset ID for updateDraft endpoint from IP: ' . $request->getClientIp());
                throw new BadRequestException();
            }

            $oldDataset = $this->datasetRepository->find($id);
            if (!$oldDataset) {
                $this->logger->error('Dataset not found for updateDraft endpoint with ID: ' . $id . ' from IP: ' . $request->getClientIp());
                throw $this->createNotFoundException();
            }

            if ($submit === "true") {
                $dataset = $this->datasetService->updateDraft($oldDataset, $data, true, $userId);
            }
            else {
                $dataset = $this->datasetService->updateDraft($oldDataset, $data, false, $userId);
            }

            $message = $submit === "true" ? 'Draft submitted for publication successfully!' : 'Draft updated successfully!';

            return $this->json([
                'message' => $message,
                'dataset' => [
                    'doi' => $dataset->getDoi(),
                    'updatedAt' => $dataset->getUpdatedAt(),
                    'id' => $dataset->getId()

                ]
            ], Response::HTTP_OK);
        } catch (\Throwable $e) {
            $this->logger->error('Error in updateDraft', ['exception' => $e]);
            throw new InternalErrorException();
        }
    }

    /**
     * Request deletion of a dataset by sending a notification to admins.
     *
     * @param Request $request HTTP request containing message and email
     * @param string  $id      Dataset identifier
     * @return Response JSON response confirming the request was sent
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/data/delete-request/{id}', methods: ['POST'])]
    public function deleteRequest(Request $request, string $id): Response
    {
        $datasetId = $id;
        // Support JSON payloads (axios sends application/json) and form-encoded data
        $content = $request->getContent();
        $json = [];
        if (!empty($content)) {
            $json = json_decode($content, true) ?: [];
        }
        $message = $request->request->get('message') ?? ($json['message']);
        $email = $request->request->get('email') ?? ($json['email']);

        $response = $this->datasetService->deleteRequest($datasetId, $message, $email);
        return new Response($response, 200, ['Content-Type' => 'application/json']);
    }

    /**
     * Remove dataset from database but keep a copy in another location.
     * Deactivates the DOI and notifies authors and admins.
     *
     * @param Request $request HTTP request containing the authors list
     * @param string  $id      Dataset identifier
     * @return Response JSON response confirming deletion or error
     */
    #[Route('/api/data/delete/{id}',methods: ['POST'])]
    public function delete(Request $request, string $id): Response
    {
        $dataset = $this->datasetRepository->find($id);

        if (!$dataset) {
            throw $this->createNotFoundException('Dataset not found');
        }
        $currentUser = $this->getUser();
        $callerId = $currentUser instanceof User ? $currentUser->getId() : null;

        if (!$this->isGranted(DatasetVoter::DELETE, $dataset)) {
            $this->logger->error('Unauthorized delete attempt for dataset ID: ' . $id . ' by user ID: ' . $callerId . ' from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }

        try{
            $this->datasetService->delete($dataset);  
        } catch (\Throwable $e) {
            $this->logger->error('Failed to delete dataset ID: ' . $id . ' error: ' . $e->getMessage(), ['exception' => $e]);
            throw new InternalErrorException();
        }
        return new Response(json_encode(['status' => 'Dataset deleted']), 200, ['Content-Type' => 'application/json']);
    }

    /**
     * Remove draft from database
     *
     * @param Request $request HTTP request containing the authors list
     * @param string  $id      Dataset identifier
     * @return Response JSON response confirming deletion or error
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/data/delete-draft/{id}',methods: ['POST'])]
    public function deleteDraft(Request $request, string $id): Response
    {
        $dataset = $this->datasetRepository->find($id);
        if (!$dataset) {
            throw $this->createNotFoundException('Dataset not found');
        }
        if($dataset->getVersion()!="v0"){
            throw new \Exception('Not a draft');
        }

        $currentUser = $this->getUser();
        $callerId = $currentUser instanceof User ? $currentUser->getId() : null;
        if (!$this->isGranted(DatasetVoter::DELETE_DRAFT, $dataset)) {
            $this->logger->error('Unauthorized delete attempt for draft dataset ID: ' . $id . ' by user ID: ' . $callerId . ' from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }

        $doi = $dataset ? $dataset->getDoi() : null;
        
        $authors = $dataset->getUsers()->toArray();

        try{
            // Remove dataset files from storage
            foreach ($dataset->getDoc() as $docEntry) {
                $filePath = $docEntry['url'] ?? null;
                if ($filePath && is_file($filePath) && is_readable($filePath)) {
                    unlink($filePath);
                }
            }
            // Remove the folder containing the dataset files if it exists
            $datasetFolder = dirname($dataset->getDoc()[0]['url'] ?? '');
            if ($datasetFolder && is_dir($datasetFolder)) {
                rmdir($datasetFolder);
            }
            // Remove the draft dataset from the database
            $this->entityManager->remove($dataset);
            $this->entityManager->flush();
            $this->mailService->sendDatasetDeletionConfirmation($doi, $authors, true);
        } catch (\Throwable $e) {
            $this->logger->error('Error deleting draft dataset', ['exception' => $e]);
            throw new InternalErrorException();
        }
        return new Response(json_encode(['status' => 'Draft dataset deleted']), 200, ['Content-Type' => 'application/json']);
    }

    /**
     * Stream a stored dataset file. Handles CORS preflight and authenticated download.
     * 
     * @param Request $request HTTP request containing fileName, dataset id, user info, and download flag
     * @return Response Binary file response for the requested file or JSON error response
     */
    #[Route('/api/data/download/', methods: ['GET','OPTIONS'])]
    public function downloadFile(Request $request): Response
    {
        if ($request->getMethod() === 'OPTIONS') {
            $resp = new Response('', Response::HTTP_NO_CONTENT);
            $origin = $request->headers->get('Origin');
            $allowedOrigins = array_filter(array_map('trim', explode(',', $_ENV['CORS_ALLOWED_ORIGINS'] ?? '')));
            // Only reflect + allow credentials for known origins — never '*' with credentials.
            if ($origin !== null && in_array($origin, $allowedOrigins, true)) {
                $resp->headers->set('Access-Control-Allow-Origin', $origin);
                $resp->headers->set('Access-Control-Allow-Credentials', 'true');
            }
            $resp->headers->set('Access-Control-Allow-Methods', 'GET, OPTIONS');
            $resp->headers->set('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
            $resp->headers->set('Access-Control-Expose-Headers', 'Content-Disposition, Content-Type');
            $resp->headers->set('Access-Control-Max-Age', '3600');
            return $resp;
        }

        $requestQuery = $request->query->all();
        $requestedUrl = $requestQuery['url'] ?? null;
        $savedName = $requestedUrl ? basename($requestedUrl) : null;

        if (!$savedName) {
            $this->logger->error('Missing url parameter for downloadFile endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        $dataset = $this->datasetRepository->findOneBy(['id' => $requestQuery['dataset'] ?? null]);
        if (!$dataset) {
            $versioning = $this->entityManager->getRepository(\App\Entity\DatasetVersioning::class);
            $dataset = $versioning->findOneBy(['originalId' => $requestQuery['dataset'] ?? null]);
            if (!$dataset) {
                $this->logger->error('Dataset not found for downloadFile endpoint with ID: ' . ($requestQuery['dataset'] ?? 'null') . ' from IP: ' . $request->getClientIp());
                throw $this->createNotFoundException();
            }
        }

        // Access control: same rule as show() — restricted datasets require permission or a valid token.
        $validToken = false;
        $rawToken = $requestQuery['token'] ?? null;
        if (is_string($rawToken) && $rawToken !== '') {
            $validToken = $this->datasetService->checkTokenAccess($dataset->getId(), $rawToken);
        }
        $metadata = $dataset->getMetadata();

        $userPermitted = $this->isGranted(DatasetVoter::VIEW, $dataset) || $validToken;

        if (isset($metadata['accessType']) && $metadata['accessType'] !== 'Open' && !$userPermitted) {
            $this->logger->error('Access denied for downloadFile endpoint with ID: ' . ($requestQuery['dataset'] ?? 'null') . ' from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }

        // Never trust the client-supplied path. Only serve a file actually listed on this dataset.
        $docEntries = $dataset->getDoc() ?? [];
        $matchedEntry = null;
        foreach ($docEntries as $entry) {
            if (($entry['saved'] ?? null) === $savedName) {
                $matchedEntry = $entry;
                break;
            }
        }
        if (!$matchedEntry) {
            $this->logger->error('File not found for downloadFile endpoint with ID: ' . ($requestQuery['dataset'] ?? 'null') . ' from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }

        $candidatePath = $matchedEntry['url'] ?? null;
        $uploadRoot = realpath(rtrim($_ENV['UPLOAD_DIR'], DIRECTORY_SEPARATOR));
        $realPath = $candidatePath ? realpath($candidatePath) : false;

        if ($uploadRoot === false || $realPath === false
            || !str_starts_with($realPath . DIRECTORY_SEPARATOR, $uploadRoot . DIRECTORY_SEPARATOR)
            || !is_readable($realPath)) {
            $this->logger->error('Blocked download outside upload root for dataset ' . $dataset->getId());
            throw $this->createNotFoundException();
        }

        if (($requestQuery['download'] ?? null) === "true") {
            $currentUser = $this->getUser();
            $userId = $currentUser instanceof User ? $currentUser->getId() : null;
            if ($userId === null) { // if not authenticated, use anonymous token from request
                $userId = $requestQuery['user'];
                if ($userId === null) {
                    $this->logger->error('Missing user identifier for downloadFile endpoint with ID: ' . ($requestQuery['dataset'] ?? 'null') . ' from IP: ' . $request->getClientIp());
                    throw new BadRequestException();
                }
            }
            $this->setDownloads($dataset, $userId, $savedName);
        }

        $response = new BinaryFileResponse($realPath);
        if (class_exists(\finfo::class)) {
            try {
                $finfoObj = new \finfo(FILEINFO_MIME_TYPE);
                $mime = $finfoObj->file($realPath) ?: null;
                if ($mime) {
                    $response->headers->set('Content-Type', $mime);
                }
            } catch (\Throwable $e) {
                $this->logger->error('Failed to determine file MIME type for downloadFile endpoint with ID: ' . ($requestQuery['dataset'] ?? 'null') . ' error: ' . $e->getMessage());
                throw new InternalErrorException();
            }
        }

        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $savedName);
        return $response;
    }

    /**
     * Modify a single metadata field of an existing dataset.
     * Currently supports 'accessType' and 'license' keys.
     *
     * @param Request $request HTTP request with JSON body containing id, key, and value
     * @return Response JSON response confirming update or error
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/data/db-modify', methods: ['POST'])]
    public function dbModify(Request $request): Response
    {
        $notifyOpen = false;
        $content = $request->getContent();
        $json = json_decode($content, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error('Invalid JSON payload for dbModify endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        $datasetId = $json['id'] ?? null;
        $key = $json['key'] ?? null;
        $value = $json['value'] ?? null;
        $embargoDate = $json['embargoDate'] ?? null;

        if (!$datasetId) {
            $this->logger->error('Missing id for dbModify endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }
        if (!$key) {
            $this->logger->error('Missing key for dbModify endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        $dataset = $this->datasetRepository->findOneby(['id' => $datasetId]);
        if (!$dataset) {
            $this->logger->error('Dataset not found for dbModify endpoint from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }

        if (!$this->isGranted(DatasetVoter::EDIT, $dataset)) {
            $this->logger->error('Permission denied for dbModify endpoint from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }
        
        if ($key === 'accessType') {
            $metadata = $dataset->getMetadata();
            $metadata['accessType'] = $value;
            if ($value === 'Open') {
                $metadata['embargoDate'] = (new \DateTimeImmutable())->format('Y-m-d');
                $notifyOpen = true;
            }
            elseif ($value === 'Embargo') {
                $metadata['embargoDate'] = $embargoDate;
            }
            elseif ($value === 'Closed'){
                $metadata = array_filter($metadata, function($k) {
                    return $k !== 'embargoDate';
                }, ARRAY_FILTER_USE_KEY);
            }
            $dataset->setMetadata($metadata);
        } else if ($key === 'license') {
            $metadata = $dataset->getMetadata();
            $metadata['license'] = $value;
            $dataset->setMetadata($metadata);
        } else {
            $this->logger->error('Unsupported key for modification in dbModify endpoint from IP: ' . $request->getClientIp() . ' key: ' . $key);
            throw new BadRequestException();
        }

        $dataset->setUpdatedAt(new \DateTimeImmutable());

        $this->entityManager->persist($dataset);
        $this->entityManager->flush();

        // Update datacite
        try{
            $this->datasetService->updateDataciteVersion($dataset);

        }catch(\Throwable $e){
           $this->logger->error('Error updating DataCite metadata after db modification : ' . $e->getMessage());
           throw new InternalErrorException();
        }

        if($notifyOpen) {
            $this->datasetService->notifySubscribers($dataset, true);
        }
        return $this->json(['message' => 'Dataset updated successfully', 'doi' => $dataset->getDoi()], Response::HTTP_OK);

    }

    /**
     * Generate and return DataCite XML metadata for a dataset.
     *
     * @param Request           $request HTTP request with 'id' query parameter
     * @param DatasetRepository $repo    Dataset repository
     * @return Response JSON response containing the XML string
     */
    #[Route('/api/data/getXML', methods: ['GET'])]
    public function getXML(Request $request, DatasetRepository $repo): Response
    {
        $id = $request->query->get('id');
        if (!$id) {
            $this->logger->error('Missing id parameter for getXML endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        $dataset = $repo->findOneBy(['id' => $id]);

        if (!$dataset) {
            // fallback: try the versioning repository (archived/old versions)
            $versioning = $this->entityManager->getRepository(\App\Entity\DatasetVersioning::class);
            $dataset = $versioning->findOneBy(['originalId' => $id]);
            if (!$dataset) {
                $this->logger->error('Dataset not found for getXML endpoint with ID: ' . $id . ' from IP: ' . $request->getClientIp());
                throw $this->createNotFoundException();
            }
        }

        $xmlContent = $this->datasetService->generateXML($dataset);

        return $this->json(['xml' => $xmlContent->asXML()], Response::HTTP_OK);
    }

    /**
     * Generate and return Dublin Core XML metadata for a dataset.
     *
     * @param Request           $request HTTP request with 'id' query parameter
     * @param DatasetRepository $repo    Dataset repository
     * @return Response JSON response containing the XML string
     */
    #[Route('/api/data/getDublinCore', methods: ['GET'])]
    public function getDublincore(Request $request, DatasetRepository $repo): Response
    {
        $id = $request->query->get('id');
        if (!$id) {
            $this->logger->error('Missing id parameter for getDublinCore endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        $dataset = $repo->findOneBy(['id' => $id]);
        if (!$dataset) {
            $versioning = $this->entityManager->getRepository(\App\Entity\DatasetVersioning::class);
            $dataset = $versioning->findOneBy(['originalId' => $id]);
            if (!$dataset) {
                throw $this->createNotFoundException('Dataset not found for ID: ' . $id);
            }
        }
        
        $xmlContent = $this->datasetService->generateDublinCore($dataset);

        return $this->json(['dublinCore' => $xmlContent->asXML()], Response::HTTP_OK);
    }

    /**
     * Allow reviewers to submit a review for a dataset, including status, reviewer name, and message.
     * Updates the dataset's review status and notifies authors accordingly.
     * 
     * Expected JSON payload:
     * {
     *   "status": "true" | "false",
     *   "reviewer": "Reviewer Email",
     *   "message": "Optional message for authors"
     * }
     * true for accepted and false for rejected
     * 
     * @param Request $request HTTP request containing review data
     * @param DatasetRepository $repo Dataset repository to find the dataset
     * @param string $id Dataset identifier
     * @return Response JSON response confirming the review submission or error
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/data/review/{id}', methods: ['POST', 'OPTIONS'])]
    public function review(Request $request, DatasetRepository $repo, string $id): Response
    {
        $content = $request->getContent();
        $json = json_decode($content, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error('Invalid JSON payload for review endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }
        
        $dataset = $repo->findoneBy(['id' => $id]);
        if (gettype($dataset) === 'string') {
            throw $this->createNotFoundException('Dataset not found for ID: ' . $dataset);
        }

        if (!$dataset || !$this->isGranted(DatasetVoter::REVIEW, $dataset)) {
            $this->logger->error('Permission denied for review endpoint with ID: ' . $id . ' from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }
        

        try {
            $this->datasetService->review($dataset,$json['status'], $json['reviewer'], $json['message']);
        } catch (\Exception $e) {
            $this->logger->error('Error occurred while reviewing dataset with ID: ' . $id . ' error: ' . $e->getMessage());
            throw new InternalErrorException();
        }

        return $this->json(['message' => 'Dataset reviewed successfully'], Response::HTTP_OK);
    }

    /**
     * Fetch datasets eligible for review by a given reviewer.
     * Admins receive all non-draft datasets; reviewers receive datasets
     * matching their research field categories.
     * 
     * @param Request $request HTTP request containing currentUser query parameter
     * @return Response JSON response containing the list of datasets for review or error
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/data/fetchreview', methods: ['GET', 'OPTIONS'])]
    public function fetchReview(Request $request): Response
    {   
        if (!$this->isGranted(DatasetVoter::REVIEW_ANY)) {
            $this->logger->error('Permission denied for fetchReview endpoint from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }

        $currentUser = $this->getUser();
        if (!$currentUser instanceof User || $currentUser->getId() === null) {
            $this->logger->error('Authenticated user is required for fetchReview endpoint from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }
        $reviewer = $currentUser->getId();
        $page     = max(1, (int) $request->query->get('page', 1));
        $pageSize = min(1000, max(1, (int) $request->query->get('pageSize', 30)));
        $reviewed = $request->query->has('reviewed')
            ? filter_var($request->query->get('reviewed'), FILTER_VALIDATE_BOOLEAN)
            : null;

        $result = $this->datasetService->fetchReview($reviewer, $reviewed, ($page - 1) * $pageSize, $pageSize);

        $json = array_map(function($d) {
            return [
                'id' => $d->getId(),
                'doi' => $d->getDoi(),
                'title' => $d->getMetadata()['title'] ?? null,
                'scientificDomain' => array_map(fn($cat) => $cat->getName(), $d->getCategories()->toArray())?? null,
                'authors' => $d->getMetadata()['auteur'] ?? null,
                'CreatedAt' => $d->getCreatedAt(),
                'reviewed' => $d->isReviewed(),
                'reviewedBy' => $d->getReviewedBy(),
                'reviewedAt' => $d->getReviewedAt(),
            ];
        }, $result['items']);

        return $this->json([
            'datasets' => $json,
            'total'    => $result['total'],
            'page'     => $page,
            'pageSize' => $pageSize,
        ], Response::HTTP_OK);
    }

    /**
     * Fetch datasets eligible for review by a given reviewer.
     * Admins receive all non-draft datasets; reviewers receive datasets
     * matching their research field categories.
     * 
     * @param Request $request HTTP request containing currentUser query parameter
     * @param int $id Reviewer's user ID to fetch datasets for
     * @return Response JSON response containing the list of datasets for review or error
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/data/details/{id}', methods: ['GET', 'OPTIONS'])]
    public function fetchReviewDetails(Request $request, int $id): Response
    {   
        $currentUser = $this->getUser();
        if (!$currentUser instanceof User || $currentUser->getId() === null) {
            $this->logger->error('Authenticated user is required for fetchReviewDetails endpoint from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }

        $dataset = $this->datasetRepository->find($id);
        if (!$dataset) {
            $this->logger->error('Dataset not found for ID: ' . $id . ' from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }

        if (!$this->isGranted(DatasetVoter::REVIEW, $dataset)) {
            $this->logger->error('Permission denied for fetchReviewDetails endpoint with ID: ' . $id . ' from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }

        $reviewer = $currentUser->getId();
        $results = $this->datasetService->fetchDetails($reviewer, $id);
        return $this->json(['fields' => $results['fields'], 'files' => $results['files']], Response::HTTP_OK);
    }

    /**
     * Retrieve general statistics for a dataset.
     *
     * @param int $id Dataset identifier
     * @param DatasetRepository $repo Dataset repository to find the dataset
     * @return Response JSON response containing the statistics or error
     */
    #[Route('/api/data/stats/{id}', methods: ['GET', 'OPTIONS'])]
    public function generalStats(int $id, DatasetRepository $repo): Response
    {
        $dataset = $repo->findOneBy(['id' => $id]);
        if (!$dataset) {
            $versioning = $this->entityManager->getRepository(\App\Entity\DatasetVersioning::class);
            $dataset = $versioning->findOneBy(['originalId' => $id]);
            if (!$dataset) {
                throw $this->createNotFoundException('Dataset not found for ID: ' . $id);
            }
        }
        
        $totalViews = $this->getViews($dataset);
        $downloads = $this->getDownloads($dataset);
        $totalDownloads = array_sum(array_map(fn($v) => is_array($v) ? count($v) : 0, $downloads));

        return $this->json([
            'totalViews' => $totalViews,
            'totalDownloads' => $totalDownloads,
            'downloads' => $downloads
        ], Response::HTTP_OK);
    }

    /**
     * Update dataset view statistics by recording the user who viewed a dataset.
     *
     * @param Request $request HTTP request containing datasetId and user information
     * @param DatasetRepository $repo Dataset repository to find the dataset
     * @return Response JSON response confirming the update or error
     */
    #[Route('/api/stats/views', methods: ['POST', 'OPTIONS'])]
    public function viewStatsUpdate(Request $request, DatasetRepository $repo): Response
    {
        $datasetId = json_decode($request->getContent(), true)['datasetId'] ?? null;

        if (!$datasetId) {
            $this->logger->error('Missing datasetId parameter for viewStatsUpdate endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        $dataset = $repo->findOneBy(['id' => $datasetId]);
        if (!$dataset) {
            // try archived/versioning table
            $versioning = $this->entityManager->getRepository(\App\Entity\DatasetVersioning::class);
            $dataset = $versioning->findOneBy(['originalId' => $datasetId]);
            if (!$dataset) {
                $this->logger->error('Dataset not found for ID: ' . $datasetId . ' from IP: ' . $request->getClientIp());
                throw $this->createNotFoundException();
            }
        }

        $currentUser = $this->getUser();
        $payload = json_decode($request->getContent(), true) ?? [];
        $userId = $currentUser instanceof User ? $currentUser->getId() : ($payload['user'] ?? null);
        $this->setViews($dataset, $userId);

        return $this->json(['success' => 'Dataset stats updated successfully'], Response::HTTP_OK);
    }

    /**
     * Allow users to request open access to a dataset by sending a notification to the authors of the dataset.
     *
     * Expected JSON payload:
     * {
     *  "datasetId": 123,
     *  "message": "Optional message",
     *  "altcha": "..."
     * }
     * Note: userEmail / userFullName are IGNORED for authenticated users; identity
     * is always derived server-side from the security context in that case.
     *
     * @param Request $request
     * @param DatasetRepository $repo
     * @param DatasetTokenAccessRepository $tokenRepo
     * @return Response
     */
    #[Route('/api/data/requestOpenAccess', methods: ['POST'])]
    public function requestOpenAccess(Request $request, DatasetRepository $repo, DatasetTokenAccessRepository $tokenRepo): Response 
    {
        $content = $request->getContent();
        $json = json_decode($content, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error('Invalid JSON payload for requestOpenAccess endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        // Expecting datasetId and user id in the payload
        $datasetId = $json['datasetId'] ?? null;

        if (!$datasetId) {
            $this->logger->error('Missing datasetId parameter for requestOpenAccess endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        $dataset = $repo->findOneBy(['id' => $datasetId]);
        if (!$dataset) {
            $this->logger->error('Dataset not found for requestOpenAccess endpoint from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }

        $currentUser = $this->getUser();

        if ($currentUser) {
            // Authentificated: ignore userEmail/userFullName from request, use server-side identity instead
            $userEmail = $currentUser instanceof User ? $currentUser->getEmail() : null;
            $firstname = $currentUser instanceof User ? $currentUser->getFirstname() : null;
            $lastname = $currentUser instanceof User ? $currentUser->getName() : null;
            $userFullName = trim(($firstname ?? '') . ' ' . ($lastname ?? ''));
            // Anti-spam: require a solved ALTCHA proof-of-work challenge before sending any mail
            if (!$this->altchaService->verify($json["altcha"] ?? null)) {
                $this->logger->error('Captcha verification failed for message sending from ' . $userEmail . ' with IP: ' . $request->getClientIp());
                throw new BadRequestException();
            }
        } else {
            // Anti-spam: require a solved ALTCHA proof-of-work challenge before sending any mail
            $sender = $json["userEmail"] ?? $json['userId'] ?? ($request->getClientIp() ?? 'unknown');
            if (!$this->altchaService->verify($json["altcha"] ?? null)) {
                $this->logger->error('Captcha verification failed for message sending from ' . $sender . ' with IP: ' . $request->getClientIp());
                throw new BadRequestException();
            }

            $userEmail    = $json['userEmail'] ?? null;
            $userFullName = $json['userFullName'] ?? null;

            if (!$userEmail || !filter_var($userEmail, FILTER_VALIDATE_EMAIL)) {
                $this->logger->error('Missing or invalid userEmail parameter for requestOpenAccess (anonymous) from IP: ' . $request->getClientIp());
                throw new BadRequestException();
            }
            if (!$userFullName) {
                $this->logger->error('Missing userFullName parameter for requestOpenAccess (anonymous) from IP: ' . $request->getClientIp());
                throw new BadRequestException();
            }

            // Quota by ip and by email address to prevent abuse of the open access request feature
            $this->rateLimitGuard->enforce($this->IpLimiter, $request->getClientIp() ?? 'unknown', 'access_ip', 'access_request', $request);
            $this->rateLimitGuard->enforce($this->mailLimiter, strtolower($userEmail), 'access_account', 'access_request', $request);

            // if the user already has access, we rotate the token instead of sending a new request
            $existingToken = $tokenRepo->findOneBy([
                'email'     => $userEmail,
                'datasetId' => (int) $datasetId,
            ]);
            if ($existingToken) {
                $newToken = $this->datasetService->rotateToken($existingToken); // rotate the token to invalidate the old one
                $this->mailService->sendDatasetAccessGrantToken($dataset, $userEmail, $newToken);
                return $this->json(['message' => 'You already have access to this dataset, a new access link has been sent by email'], Response::HTTP_OK);
            }
            
        }

        $message = is_string($json['message'] ?? null) ? $json['message'] : '';
        $user = $currentUser; // can be null for anonymous requests, in which case userEmail/userFullName are used instead

        try {
            $this->mailService->sendRequestOpenAccessNotification($dataset, $user, $message, $userEmail, $userFullName);
            return $this->json(['message' => 'Open access request sent successfully'], Response::HTTP_OK);
        } catch (\Throwable $e) {
            $this->logger->error('Error sending open access request notification', ['exception' => $e]);
            throw new InternalErrorException();
        }
    }

    /**
     * Allow dataset authors to grant access to a dataset for a specific user by updating the dataset's access list and sending a notification to the user.
     * 
     * Expected JSON payload:
     * {
     *  "datasetId": 123,
     *  "user": "User Name or ID"
     * }
     * 
     * @param Request $request HTTP request containing datasetId and user information
     * @return Response JSON response confirming access was granted or error
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/data/grantAccess', methods: ['POST'])]
    public function grantAccess(Request $request): Response
    {
        $currentUser = $this->getUser();
        $callerId = $currentUser instanceof User ? $currentUser->getId() : null;

        $content = $request->getContent();
        $json = json_decode($content, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error('Invalid JSON payload for grantAccess endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        // Expecting datasetId and user id in the payload
        $datasetDoi = $json['datasetDoi'] ?? null;
        $userId = $json['user'] ?? null;

        $dataset = $this->datasetRepository->findOneBy(['DOI' => $datasetDoi]);
        if (!$dataset) {
            $this->logger->error('Dataset not found for grantAccess endpoint from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }

        if (!$this->isGranted(DatasetVoter::ACCESS_MANAGE, $dataset)) {
            $this->logger->error('Permission denied for grantAccess endpoint from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }

        try {
            // Authorization already handled by voter on this dataset.
            $this->datasetService->grantAccess($datasetDoi, $userId);
        } catch (\Throwable $e) {
            $this->logger->error('Error granting access', ['exception' => $e]);
            throw new InternalErrorException();
        }
        return $this->json(['message' => 'Access granted and notification sent successfully'], Response::HTTP_OK);
        
    }

    /**
     * Create access token and update the dataset's access list.
     * 
     * @param Request $request HTTP request containing datasetId and user information
     * @return Response JSON response confirming access was granted or error
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/data/createAccessToken/{id}', methods: ['POST'])]
    public function createToken(int $id, Request $request, DatasetRepository $repo,): Response
    {
        $dataset = $repo->findOneBy(['id' => $id]);
        if (!$dataset) {
            $this->logger->error('Dataset not found for createToken endpoint from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }
        $content = json_decode($request->getContent(), true);
        $tokenName = $content['tokenName'] ?? null;
        if (!$tokenName) {
            $this->logger->error('Missing token name createToken endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        if (!$this->isGranted(DatasetVoter::ACCESS_MANAGE, $dataset)) {
            $this->logger->error('Permission denied for createToken endpoint from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }

        try {

            $tokenValue = $this->datasetService->createAccessToken($dataset, $tokenName);
            if ($tokenValue === 'taken') {
                $this->logger->error('Token name already exists for dataset ID: ' . $id . ' from IP: ' . $request->getClientIp());
                throw new RuntimeException('Token name already exists for this dataset');
            }
            
        } catch (\Throwable $e) {
            if ($e instanceof RuntimeException) {
                throw $e; // Re-throw RuntimeException for token name conflict
            }
            $this->logger->error('Error creating access token', ['exception' => $e]);
            throw new InternalErrorException();
        }
        return $this->json(['token' => $tokenValue], Response::HTTP_OK);
    }

    /**
     * Get list of users which have access to a given dataset
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/data/getUsersWithAccess', methods: ['GET'])]
    public function getAccessList(Request $request, DatasetRepository $repo, UserRepository $userRepo, DatasetTokenAccessRepository $tokenAccessRepo): Response
    {
        $datasetId = $request->query->get('datasetId');
        if (!$datasetId) {
            $this->logger->error('Missing datasetId parameter for getUsersWithAccess endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        $dataset = $repo->findOneBy(['id' => $datasetId]);
        if (!$dataset) {
            $this->logger->error('Dataset not found for getUsersWithAccess endpoint from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }

        if (!$this->isGranted(DatasetVoter::ACCESS_MANAGE, $dataset)) {
            $this->logger->error('Permission denied for getUsersWithAccess endpoint from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }

        // Ordar user with access by firstname and name
        $accessList = $dataset->getAccessList() ?? [];
        $usersWithAccess = [];
        foreach ($accessList as $userId) {
            $user = $userRepo->find($userId);
            if ($user) {
                $usersWithAccess[] = ['id' => $user->getId(), 'name' => $user->getFirstname() . ' ' . $user->getName()];
            }
        }
        
        // Access with token by email
        $tokens = $tokenAccessRepo->findBy(['datasetId' => (int) $datasetId]);
        $emailsWithAccess=[];
        $tokenLink=[];
        foreach ($tokens as $tokenAccess) {
            $email = $tokenAccess->getEmail();
            if ($email) {
                // Token without email
                if ($email === '@ordar'){
                    $tokenLink[] = ['id' => null, 'name' => $tokenAccess->getName()];
                }
                else{
                    $emailsWithAccess[] = ['id' => null, 'name' => $email];
                }
            }
        }

        return $this->json(['usersWithAccess' => $usersWithAccess, 'emailsWithAccess' => $emailsWithAccess, 'tokenLink' => $tokenLink], Response::HTTP_OK);
    }

    /**
     * Remove a user from the dataset's access list, effectively revoking their access to the dataset.
     * 
     * @param Request $request HTTP request containing datasetId and user information
     * @param DatasetRepository $repo Dataset repository to find the dataset
     * @param UserRepository $userRepo User repository to find user information
     * @param DatasetTokenAccessRepository $tokenAccessRepo Repository to find token-based access entries
     * @return Response JSON response confirming access was revoked or error
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/data/revokeAccess', methods: ['POST'])]
    public function revokeAccess(Request $request, DatasetRepository $repo, UserRepository $userRepo, DatasetTokenAccessRepository $tokenAccessRepo): Response
    {
        $content = $request->getContent();
        $json = json_decode($content, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error('Invalid JSON payload for revokeAccess endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }
        // Expecting datasetId and user id in the payload
        $datasetId = $json['datasetId'] ?? null;
        $userId = $json['user'] ?? null;
        if (!$datasetId) {
            $this->logger->error('Missing datasetId for revokeAccess endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }
        if (!$userId) {
            $this->logger->error('Missing userId for revokeAccess endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }
        $dataset = $repo->findOneBy(['id' => $datasetId]);
        if (!$dataset) {
            $this->logger->error('Dataset not found for revokeAccess endpoint from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }

        if (!$this->isGranted(DatasetVoter::ACCESS_MANAGE, $dataset)) {
            $this->logger->error('Permission denied for revokeAccess endpoint from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }

        // If it is a token with an email
        if (str_contains($userId, '@')) {
            $tokenAccess = $tokenAccessRepo->findOneBy([
                'datasetId' => (int) $datasetId,
                'email' => $userId,
            ]);

            if (!$tokenAccess) {
                $this->logger->error('Token access not found for revokeAccess endpoint from IP: ' . $request->getClientIp());
                throw $this->createNotFoundException();
            }

            try {
                $this->entityManager->remove($tokenAccess);
                $this->entityManager->flush();
                $this->mailService->sendDatasetAccessRevokedNotification($dataset, $userId);
                return $this->json(['message' => 'Token access revoked successfully'], Response::HTTP_OK);
            } catch (\Throwable $e) {
                $this->logger->error('Error revoking token access', ['exception' => $e]);
                throw new InternalErrorException();
            }
        }

        // Try if it is a user
        try{
            $user = $userRepo->find($userId);
            if (!$user) {
                $this->logger->error('User not found for revokeAccess endpoint from IP: ' . $request->getClientIp());
                throw $this->createNotFoundException();
            }

            $accessList = $dataset->getAccessList() ?? [];
            if (!in_array($user->getId(), $accessList, true)) {
                $this->logger->error('User does not have access to this dataset for revokeAccess endpoint from IP: ' . $request->getClientIp());
                throw $this->createNotFoundException();
            }

            try {
                $updatedAccessList = array_values(array_filter(
                    $accessList,
                    static fn ($accessUserId): bool => $accessUserId !== $user->getId()
                ));

                $dataset->setAccessList($updatedAccessList);
                $this->entityManager->persist($dataset);
                $this->entityManager->flush();
                $this->mailService->sendDatasetAccessRevokedNotification($dataset, $user->getEmail());
                return $this->json(['message' => 'Access revoked successfully'], Response::HTTP_OK);
            } catch (\Throwable $e) {
                $this->logger->error('Error revoking user access', ['exception' => $e]);
                throw new InternalErrorException();
            }
        }catch (Exception $e){
            // Check if it is a token without email
            if (str_contains($e->getMessage(), "invalid input syntax for type integer:")){
                // If the userId doesn't correspond to a user it is a token
                $tokenAccess = $tokenAccessRepo->findOneBy([
                    'datasetId' => (int) $datasetId,
                    'name' => $userId,
                ]);
                // If token is found
                if ($tokenAccess) {
                    try {
                        $this->entityManager->remove($tokenAccess);
                        $this->entityManager->flush();
                        return $this->json(['message' => 'Token access revoked successfully'], Response::HTTP_OK);
                    } catch (\Throwable $e) {
                        $this->logger->error('Error revoking token access', ['exception' => $e]);
                        throw new InternalErrorException();
                    }
                }
                else{
                    $this->logger->error('Token not found for revokeAccess endpoint from IP: ' . $request->getClientIp());
                    throw $this->createNotFoundException();
                }
            }
            else{
                $this->logger->error('Failed to revoke access', ['exception' => $e]);
                throw new InternalErrorException();
            }
            
        }
    }

    /**
     * Add a user as an author to a dataset by updating the user / dataset relation
     * 
     * @param Request $request HTTP request containing datasetId and user information
     * @param DatasetRepository $repo Dataset repository to find the dataset
     * @param UserRepository $userRepo User repository to find user information
     * @return Response JSON response confirming the author was added or error
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/data/addAuthor', methods: ['POST'])]
    public function addAuthor(Request $request, DatasetRepository $repo, UserRepository $userRepo): Response
    {
        $content = $request->getContent();
        $json = json_decode($content, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error('Invalid JSON payload for addAuthor endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        $datasetdoi = $json['datasetDoi'] ?? null;

        if (!$datasetdoi) {
            $this->logger->error('Missing datasetId for addAuthor endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        $dataset = $repo->findOneBy(['DOI' => $datasetdoi]);
        if (!$dataset) {
            $this->logger->error('Dataset not found for addAuthor endpoint from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }

        // Only an existing author or an admin can add a new author.
        if (!$this->isGranted(DatasetVoter::ACCESS_MANAGE, $dataset)) {
            $this->logger->error('Permission denied for addAuthor endpoint from IP: ' . $request->getClientIp());
            throw $this->createAccessDeniedException();
        }

        $user = $userRepo->find($json['userId']);
        if (!$user) {
            $this->logger->error('User not found for addAuthor endpoint from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }

        try {
            $dataset->addUser($user);
            $this->entityManager->persist($dataset);
            $this->entityManager->flush();
            $this->mailService->sendAuthorAddedNotification($dataset, $user);
            return $this->json(['message' => 'Author added successfully'], Response::HTTP_OK);
        } catch (\Throwable $e) {
            $this->logger->error('Error adding author to dataset', ['exception' => $e]);
            throw new InternalErrorException();
        }
    }

    /**
     * Send a request to dataset authors to add a user as an author to a dataset.
     * 
     * @param Request $request HTTP request containing datasetId, user information, and message
     * @param DatasetRepository $repo Dataset repository to find the dataset
     * @param UserRepository $userRepo User repository to find user information
     * @return Response JSON response confirming the request was sent or error
     */
    #[IsGranted('ROLE_VERIFIED')]
    #[Route('/api/data/addAuthorRequest', methods: ['POST'])]
    public function addAuthorRequest(Request $request, DatasetRepository $repo, UserRepository $userRepo): Response
    {
        $content = $request->getContent();
        $json = json_decode($content, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error('Invalid JSON payload for addAuthorRequest endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }
        
        // Expecting datasetId and user id in the payload
        $datasetId = $json['datasetId'] ?? null;
        $userId = $json['userId'] ?? null;
        $message = $json['message'] ?? null;

        if (!$datasetId) {
            $this->logger->error('Missing datasetId for addAuthorRequest endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        if (!$userId) {
            $this->logger->error('Missing userId for addAuthorRequest endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        $dataset = $repo->findOneBy(['id' => $datasetId]);
        if (!$dataset) {
            $this->logger->error('Dataset not found for addAuthorRequest endpoint from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }

        $user = $userRepo->find($userId);
        if (!$user) {
            $this->logger->error('User not found for addAuthorRequest endpoint from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }

        if (count($dataset->getUsers()) === 0) {
            $this->logger->error('User is the only author of the dataset for addAuthorRequest endpoint from IP: ' . $request->getClientIp());
            throw new \Exception('No other authors can receive the mail for this request', Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->mailService->sendAddAuthorRequestNotification($dataset, $user, $message);
            return $this->json(['message' => 'Author addition request sent successfully'], Response::HTTP_OK);
        } catch (\Throwable $e) {
            $this->logger->error('Error sending add author request notification', ['exception' => $e]);
            throw new InternalErrorException();
        }
    }

    /**
     * Check if a given user is an author of a dataset by verifying the user-dataset relationship.
     * 
     * @param Request $request HTTP request containing datasetId and userId as query parameters
     * @param DatasetRepository $repo Dataset repository to find the dataset
     * @return Response JSON response indicating whether the user is an author or error
     */
    #[Route('/api/data/isAuthor', methods: ['GET'])]
    public function isAuthor(Request $request, DatasetRepository $repo): Response
    {
        $datasetId = $request->query->get('datasetId');
        $userId = $request->query->get('userId');

        if (!$datasetId) {
            $this->logger->error('Missing datasetId parameter for isAuthor endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        if (!$userId) {
            $this->logger->error('Missing userId parameter for isAuthor endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        $dataset = $repo->findOneBy(['DOI' => $datasetId]);
        if (!$dataset) {
            $this->logger->error('Dataset not found for isAuthor endpoint from IP: ' . $request->getClientIp());
            throw $this->createNotFoundException();
        }

        $userArray = $dataset->getUsers()->toArray();
        $userArray = array_map(function($user) {
            return $user->getId();
        }, $userArray);
        $response = in_array($userId, $userArray) ? ['isAuthor' => true] : ['isAuthor' => false];
        return $this->json($response, Response::HTTP_OK);
    }

    /**
     * Helper function to retrieve a user's ID based on their email address.
     * 
     * @param string|null $email The email address of the user
     * @return int|null The ID of the user if found, or null if not found
     */
    private function getIdFromMail(?string $email): ?int
    {
        if ($email === null || trim($email) === '') return null;
        $user = $this->userRepository->findOneBy(['email' => trim($email)]);
        return $user ? $user->getId() : null;
    }

    /**
     * Fetch the synchronization status of a dataset based on its DOI.
     *
     * @param string $doi The DOI of the dataset
     * @return Response The synchronization status of the dataset
     */
    #[Route('/datasets/{doi}/sync-status', methods: ['GET'])]
    public function syncStatus(string $doi): Response
    {
        $dataset = $this->datasetRepository->findOneBy(['doi' => $doi]);
        return $this->json($dataset->getSyncState());
        // { "datacite": {"status":"done","updatedAt":"...","error":null}, "mail": {...}, ... }
    }
}