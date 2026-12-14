<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Tests\Controller\Api\V1;

use Symfony\Component\HttpFoundation\Response;
use App\Repository\StyleRepository;
use App\Service\CMS\Admin\BundleEnvelope;
use App\Tests\Controller\Api\V1\Traits\ManagesTestPagesTrait; // Add the trait

/**
 * The admin section API is mounted under the numeric page id
 * ( /admin/pages/{page_id}/sections... ), so these tests resolve the page
 * keyword to its id before issuing requests. Section mutations against the
 * seeded 'home' page are reverted by the DAMA per-test transaction rollback;
 * the lifecycle test uses its own qa_-prefixed throwaway page.
 */
class AdminSectionControllerTest extends BaseControllerTest
{
    use ManagesTestPagesTrait; // Use the trait

    private const TEST_PAGE_KEYWORD = "home"; // Using an existing page for testing
    private const LIFECYCLE_TEST_PAGE_KEYWORD = 'qa_sections_lifecycle_test_page';
    // Baseline style/field ids (seeded by the Mantine style migrations).
    private const DEFAULT_STYLE_ID_1 = 112; // alert style (has content + property fields)
    private const DEFAULT_STYLE_ID_2 = 134; // card style
    private const TITLE_FIELD_ID = 287; // content field (translatable=1, belongs to alert)
    private const CSS_FIELD_ID = 265; // radius property field (translatable=0, belongs to alert)
    private const CLOSABLE_FIELD_ID = 408; // closable property field (translatable=0 checkbox, belongs to alert)

    private ?int $testSectionId = null; // Will store the ID of a test section for child section tests

    private ?int $homePageIdCache = null;

    /**
     * Resolve and memoize the numeric id of the seeded 'home' page.
     */
    private function homePageId(): int
    {
        if ($this->homePageIdCache === null) {
            $resolved = $this->resolvePageIdByKeyword(self::TEST_PAGE_KEYWORD);
            $this->assertNotNull($resolved, "Seeded '" . self::TEST_PAGE_KEYWORD . "' page not found. Run: composer test:reset-db");
            $this->homePageIdCache = $resolved;
        }

        return $this->homePageIdCache;
    }

    /**
     * @group admin
     * @group section-lifecycle
     */
    public function testSectionLifecycleOnPage(): void
    {
        $token = $this->getAdminAccessToken();
        $pageKeyword = self::LIFECYCLE_TEST_PAGE_KEYWORD;
        $section1Id = null;
        $section2Id = null;
        $section3Id = null;

        // Ensure clean state and cleanup
        $this->deleteTestPageIfExistsWithKeyword($pageKeyword); // Use trait method for robust cleanup

        try {
            // Use trait method to create the page. Default access type is PUBLIC_PAGE.
            $this->createTestPageWithKeyword($pageKeyword);

            // Section routes are addressed by numeric page id.
            $pageId = $this->resolvePageIdByKeyword($pageKeyword);
            $this->assertNotNull($pageId, 'Lifecycle test page could not be resolved to an id');

            // 1. Add Section 1 (S1)
            $this->client->request(
                'POST',
                sprintf('/cms-api/v1/admin/pages/%d/sections/create', $pageId),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
                (string) json_encode(['styleId' => self::DEFAULT_STYLE_ID_1, 'position' => 0])
            );
            $response = $this->client->getResponse();
            $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), 'Failed to create section 1');
            $decodedResponseS1 = $this->decodeObject();
            $validationErrors = $this->jsonSchemaValidationService->validate($decodedResponseS1, 'responses/section/section_created_minimal');
            $this->assertEmpty($validationErrors, 'S1 creation response does not match schema: ' . implode(', ', $validationErrors));
            $section1Id = $this->asInt($this->jsonGet($decodedResponseS1, 'data', 'id'));
            $this->assertGreaterThan(0, $section1Id, 'Section 1 ID is null');

            // 2. Add Section 2 (S2)
            $this->client->request(
                'POST',
                sprintf('/cms-api/v1/admin/pages/%d/sections/create', $pageId),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
                (string) json_encode(['styleId' => self::DEFAULT_STYLE_ID_2, 'position' => 1])
            );
            $response = $this->client->getResponse();
            $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), 'Failed to create section 2');
            $decodedResponseS2 = $this->decodeObject();
            $validationErrors = $this->jsonSchemaValidationService->validate($decodedResponseS2, 'responses/section/section_created_minimal');
            $this->assertEmpty($validationErrors, 'S2 creation response does not match schema: ' . implode(', ', $validationErrors));
            $section2Id = $this->asInt($this->jsonGet($decodedResponseS2, 'data', 'id'));
            $this->assertGreaterThan(0, $section2Id, 'Section 2 ID is null');

            // 3. Verify S1, S2 are on the page
            $this->client->request('GET', sprintf('/cms-api/v1/admin/pages/%d/sections', $pageId), [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
            $response = $this->client->getResponse();
            $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
            $decodedResponseGet1 = $this->decodeObject();
            $validationErrors = $this->jsonSchemaValidationService->validate($decodedResponseGet1, 'responses/admin/pages/page_sections');
            $this->assertEmpty($validationErrors, 'Get sections (S1,S2) response does not match schema: ' . implode(', ', $validationErrors));
            $sections = $this->asList($this->jsonGet($decodedResponseGet1, 'data', 'sections'));
            $this->assertCount(2, $sections, 'Incorrect number of sections after adding S1, S2');
            $this->assertSame($section1Id, $this->jsonGet($sections[0], 'id'), 'S1 not at position 0');
            $this->assertSame(0, $this->jsonGet($sections[0], 'position'), 'S1 position incorrect');
            $this->assertSame($section2Id, $this->jsonGet($sections[1], 'id'), 'S2 not at position 1');
            $this->assertSame(10, $this->jsonGet($sections[1], 'position'), 'S2 position incorrect');

            // 4. Add S3 as child of S1 (first section)
            $this->client->request(
                'POST',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d/sections/create', $pageId, $section1Id),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
                (string) json_encode(['styleId' => self::DEFAULT_STYLE_ID_1, 'position' => 0])
            );
            $responseS3 = $this->client->getResponse();
            
            // Debug: Log the actual response if it's not what we expect
            if ($responseS3->getStatusCode() !== Response::HTTP_CREATED) {
                $responseContent = $responseS3->getContent();
                $this->fail(sprintf(
                    'Failed to create child section S3. Expected status %d but got %d. Response: %s', 
                    Response::HTTP_CREATED, 
                    $responseS3->getStatusCode(), 
                    $responseContent
                ));
            }
            
            $this->assertSame(Response::HTTP_CREATED, $responseS3->getStatusCode(), 'Failed to create child section S3');
            $decodedResponseS3 = $this->decodeObject();
            $validationErrors = $this->jsonSchemaValidationService->validate($decodedResponseS3, 'responses/section/section_created_minimal');
            $this->assertEmpty($validationErrors, 'S3 creation response does not match schema: ' . implode(', ', $validationErrors));
            $section3Id = $this->asInt($this->jsonGet($decodedResponseS3, 'data', 'id'));
            $this->assertGreaterThan(0, $section3Id, 'Section 3 ID is null');

            // 5. Verify Nested Structure (S1[S3], S2)
            $this->client->request('GET', sprintf('/cms-api/v1/admin/pages/%d/sections', $pageId), [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
            $responseGet3 = $this->client->getResponse();
            $this->assertSame(Response::HTTP_OK, $responseGet3->getStatusCode(), 'Failed to get sections after adding S3');
            $decodedResponseGet3 = $this->decodeObject();
            $validationErrors = $this->jsonSchemaValidationService->validate($decodedResponseGet3, 'responses/admin/pages/page_sections');
            $this->assertEmpty($validationErrors, 'Get sections (S1[S3],S2) response does not match schema: ' . implode(', ', $validationErrors));
            $sections = $this->asList($this->jsonGet($decodedResponseGet3, 'data', 'sections'));
            $this->assertCount(2, $sections, 'Incorrect number of top-level sections after adding S3');
            $this->assertSame($section1Id, $this->jsonGet($sections[0], 'id'), 'S1 is not the first section after S3 add');
            $this->assertCount(1, $this->asList($this->jsonGet($sections[0], 'children')), 'S1 does not have one child (S3) after S3 add');
            $this->assertSame($section3Id, $this->jsonGet($sections[0], 'children', 0, 'id'), 'S3 is not the child of S1 after S3 add');
            $this->assertSame($section2Id, $this->jsonGet($sections[1], 'id'), 'S2 is not the second section after S3 add');
            $this->assertEmpty($this->jsonGet($sections[1], 'children'), 'S2 should not have children after S3 add');

            // 6. Remove Child Section S3 from S1
            $this->client->request(
                'DELETE',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $section3Id),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]
            );
            $deleteResponse = $this->client->getResponse();
            
            // Debug: Log the actual response if it's not what we expect
            if ($deleteResponse->getStatusCode() !== Response::HTTP_NO_CONTENT) {
                $responseContent = $deleteResponse->getContent();
                $this->fail(sprintf(
                    'Failed to remove child section S3. Expected status %d but got %d. Response: %s', 
                    Response::HTTP_NO_CONTENT, 
                    $deleteResponse->getStatusCode(), 
                    $responseContent
                ));
            }
            
            $this->assertSame(Response::HTTP_NO_CONTENT, $deleteResponse->getStatusCode(), 'Failed to remove child section S3');

            // 7. Verify S3 Removal (S1, S2)
            $this->client->request('GET', sprintf('/cms-api/v1/admin/pages/%d/sections', $pageId), [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
            $responseGet4 = $this->client->getResponse();
            $this->assertSame(Response::HTTP_OK, $responseGet4->getStatusCode(), 'Failed to get sections after S3 removal');
            $decodedResponseGet4 = $this->decodeObject();
            $validationErrors = $this->jsonSchemaValidationService->validate($decodedResponseGet4, 'responses/admin/pages/page_sections');
            $this->assertEmpty($validationErrors, 'Get sections (after S3 removal) response does not match schema: ' . implode(', ', $validationErrors));
            $sections = $this->asList($this->jsonGet($decodedResponseGet4, 'data', 'sections'));
            $this->assertCount(2, $sections, 'Incorrect number of top-level sections after removing S3');
            $this->assertSame($section1Id, $this->jsonGet($sections[0], 'id'), 'S1 not first after S3 removal');
            $this->assertEmpty($this->jsonGet($sections[0], 'children'), 'S1 should have no children after S3 removal');
            $this->assertSame($section2Id, $this->jsonGet($sections[1], 'id'), 'S2 not second after S3 removal');

            // 8. Remove S2 from page
            $this->client->request(
                'DELETE',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $section2Id),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]
            );
            $this->assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode(), 'Failed to remove section S2');

            // 9. Remove S1 from page
            $this->client->request(
                'DELETE',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $section1Id),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]
            );
            $this->assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode(), 'Failed to remove section S1');

            // 10. Verify All Sections Gone
            $this->client->request('GET', sprintf('/cms-api/v1/admin/pages/%d/sections', $pageId), [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
            $responseGet5 = $this->client->getResponse();
            $this->assertSame(Response::HTTP_OK, $responseGet5->getStatusCode(), 'Failed to get sections after all deletes');
            $decodedResponseGet5 = $this->decodeObject();
            $validationErrors = $this->jsonSchemaValidationService->validate($decodedResponseGet5, 'responses/admin/pages/page_sections');
            $this->assertEmpty($validationErrors, 'Get sections (all gone) response does not match schema: ' . implode(', ', $validationErrors));
            $this->assertEmpty($this->jsonGet($decodedResponseGet5, 'data', 'sections'), 'Sections array not empty after deleting all sections');

        } finally {
            // Cleanup: Delete the test page using the trait method for robustness
            $this->deleteTestPageIfExistsWithKeyword($pageKeyword);
        }
    }

    // ... existing methods follow ...

    /**
     * Move an existing child section from one parent container to another (the
     * "drag a section into a different container" workflow) and reject a move
     * of a non-existent section. Complements the lifecycle test, which only
     * covers create/nest/remove, not relocation between parents.
     *
     * @group admin
     * @group section-lifecycle
     */
    public function testMoveSectionBetweenParentsAndRejectInvalidMove(): void
    {
        $token = $this->getAdminAccessToken();
        $pageKeyword = 'qa_sections_move_test_page';

        $this->deleteTestPageIfExistsWithKeyword($pageKeyword);

        try {
            $this->createTestPageWithKeyword($pageKeyword);
            $pageId = $this->resolvePageIdByKeyword($pageKeyword);
            $this->assertNotNull($pageId, 'Move test page could not be resolved to an id');

            // Two top-level container sections P1, P2 (alert style allows children).
            $p1 = $this->createTopLevelSection($pageId, $token, 0);
            $p2 = $this->createTopLevelSection($pageId, $token, 1);

            // Child C under P1.
            $this->client->request(
                'POST',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d/sections/create', $pageId, $p1),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
                (string) json_encode(['styleId' => self::DEFAULT_STYLE_ID_1, 'position' => 0])
            );
            $this->assertSame(
                Response::HTTP_CREATED,
                $this->client->getResponse()->getStatusCode(),
                'Failed to create child C: ' . $this->client->getResponse()->getContent()
            );
            $childId = $this->asInt($this->jsonGet($this->decodeObject(), 'data', 'id'));

            // Move C from P1 to P2 (oldParentSectionId detaches the old link).
            // The "add existing section to a parent" route is PUT (the DB-backed
            // route table is authoritative; the controller @method doc is stale).
            $this->client->request(
                'PUT',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d/sections', $pageId, $p2),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
                (string) json_encode(['sections' => [['sectionId' => $childId, 'oldParentSectionId' => $p1, 'position' => 0]]])
            );
            $this->assertSame(
                Response::HTTP_OK,
                $this->client->getResponse()->getStatusCode(),
                'Move between parents failed: ' . $this->client->getResponse()->getContent()
            );

            // Verify C is now under P2 and no longer under P1.
            $this->client->request(
                'GET',
                sprintf('/cms-api/v1/admin/pages/%d/sections', $pageId),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]
            );
            $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
            $sections = $this->asList($this->jsonGet($this->decodeArray(), 'data', 'sections'));
            $byId = [];
            foreach ($sections as $sectionRaw) {
                $section = $this->asArray($sectionRaw);
                $byId[$this->asInt($section['id'])] = $section;
            }
            $this->assertArrayHasKey($p1, $byId, 'P1 missing from page sections');
            $this->assertArrayHasKey($p2, $byId, 'P2 missing from page sections');
            $p1ChildIds = array_column($this->asArray($byId[$p1]['children'] ?? []), 'id');
            $p2ChildIds = array_column($this->asArray($byId[$p2]['children'] ?? []), 'id');
            $this->assertNotContains($childId, $p1ChildIds, 'Child still under old parent P1 after move');
            $this->assertContains($childId, $p2ChildIds, 'Child not under new parent P2 after move');

            // Invalid move: relocating a non-existent section must be rejected.
            $this->client->request(
                'PUT',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d/sections', $pageId, $p2),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
                (string) json_encode(['sections' => [['sectionId' => 999999]]])
            );
            $this->assertSame(
                Response::HTTP_NOT_FOUND,
                $this->client->getResponse()->getStatusCode(),
                'Move of a non-existent section should be rejected with 404'
            );
        } finally {
            $this->deleteTestPageIfExistsWithKeyword($pageKeyword);
        }
    }

    /**
     * Create a top-level section (alert style, which allows children) on a page
     * and return its id.
     */
    private function createTopLevelSection(int $pageId, string $token, int $position): int
    {
        $this->client->request(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/sections/create', $pageId),
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['styleId' => self::DEFAULT_STYLE_ID_1, 'position' => $position])
        );
        $this->assertSame(
            Response::HTTP_CREATED,
            $this->client->getResponse()->getStatusCode(),
            'Failed to create top-level section: ' . $this->client->getResponse()->getContent()
        );

        return $this->asInt($this->jsonGet($this->decodeObject(), 'data', 'id'));
    }

    /**
     * Set up before each test
     */
    protected function setUp(): void
    {
        parent::setUp();
        // Create a test section if needed for child section tests (for testCreateChildSection)
        $testName = $this->name ?? null;
        if ($testName === 'testCreateChildSection' && !$this->testSectionId) {
             // Only create if testCreateChildSection is running and it's not already created
            $this->createTestSectionForChildTest(); 
        }
    }

    /**
     * Test creating a page section
     */
    public function testCreatePageSection(): void
    {
        // Get JWT token for authentication
        $token = $this->getAdminAccessToken();
        
        // Create request data
        $requestData = [
            'styleId' => self::DEFAULT_STYLE_ID_1, 
            'position' => 0 // Add at the beginning
        ];
        
        // Send request to create a page section
        $this->client->request(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/sections/create', $this->homePageId()),
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode($requestData)
        );
        
        // Check response
        $this->assertEquals(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
        
        // Parse response data
        $data = $this->decodeObject();
        
        // Validate response structure
        $this->assertTrue(property_exists($data, 'data'), 'Response does not have data property');
        $dataData = $this->asObject($data->data);
        $this->assertTrue(property_exists($dataData, 'id'), 'Response does not have section ID');
        $this->assertTrue(property_exists($dataData, 'position'), 'Response does not have position property');
        
        // Validate response against JSON schema
        $validationErrors = $this->jsonSchemaValidationService->validate(
            $data,
            'responses/page/section_added'
        );
        $this->assertEmpty($validationErrors, 'Response does not match schema: ' . implode(', ', $validationErrors));
    }
    
    /**
     * Test creating a child section
     */
    public function testCreateChildSection(): void
    {
        // Get JWT token for authentication
        $token = $this->getAdminAccessToken();
        $homePageId = $this->homePageId();
        
        // First, create a parent section to add a child to
        $parentRequestData = [
            'styleId' => self::DEFAULT_STYLE_ID_1, 
            'position' => 0
        ];
        
        // Create parent section
        $this->client->request(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/sections/create', $homePageId),
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode($parentRequestData)
        );
        
        $parentResponse = $this->client->getResponse();
        $this->assertEquals(Response::HTTP_CREATED, $parentResponse->getStatusCode(), 'Failed to create parent section: ' . $parentResponse->getContent());
        
        $parentData = $this->asObject(json_decode((string) $parentResponse->getContent()));
        $parentSectionId = $this->asInt($this->jsonGet($parentData, 'data', 'id'));
        
        // Now create request data for child section
        $requestData = [
            'styleId' => self::DEFAULT_STYLE_ID_2, 
            'position' => 0 // Add at the beginning
        ];
        
        // Send request to create a child section
        $this->client->request(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/sections/%d/sections/create', $homePageId, $parentSectionId),
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode($requestData)
        );

        $response = $this->client->getResponse();
        
        // Debug: Log the actual response if it's not what we expect
        if ($response->getStatusCode() !== Response::HTTP_CREATED) {
            $responseContent = $response->getContent();
            $this->fail(sprintf(
                'Expected status %d but got %d. Response: %s', 
                Response::HTTP_CREATED, 
                $response->getStatusCode(), 
                $responseContent
            ));
        }

        // Check response
        $this->assertEquals(Response::HTTP_CREATED, $response->getStatusCode());
        
        // Parse response data
        $data = $this->decodeObject();
        
        // Validate response structure
        $this->assertTrue(property_exists($data, 'data'), 'Response does not have data property');
        $dataData = $this->asObject($data->data);
        $this->assertTrue(property_exists($dataData, 'id'), 'Response does not have section ID');
        $this->assertTrue(property_exists($dataData, 'position'), 'Response does not have position property');
        
        // Validate response against JSON schema
        $validationErrors = $this->jsonSchemaValidationService->validate(
            $data,
            'responses/section/child_section_added'
        );
        $this->assertEmpty($validationErrors, 'Response does not match schema: ' . implode(', ', $validationErrors));
    }
    
    /**
     * Test getting a section with fields and translations
     * @group admin
     * @group section-get
     */
    public function testGetSectionWithFields(): void
    {
        // Get JWT token for authentication
        $token = $this->getAdminAccessToken();
        
        // First, create a test section to retrieve
        $this->createTestSectionForChildTest();
        $this->assertNotNull($this->testSectionId, 'Failed to create test section');
        
        // Send request to get the section
        $this->client->request(
            'GET',
            sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $this->homePageId(), $this->testSectionId),
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]
        );
        
        // Check response (should be 200 OK)
        $response = $this->client->getResponse();
        $this->assertEquals(Response::HTTP_OK, $response->getStatusCode(), 'Failed to get section: ' . $response->getContent());
        
        // Parse response data
        $data = $this->decodeObject();
        
        // Validate response structure
        $this->assertTrue(property_exists($data, 'data'), 'Response does not have data property');
        $dataData = $this->asObject($data->data);
        $this->assertTrue(property_exists($dataData, 'section'), 'Response data does not have section property');
        $this->assertTrue(property_exists($dataData, 'fields'), 'Response data does not have fields property');
        $this->assertTrue(property_exists($dataData, 'languages'), 'Response data does not have languages property');
        
        // Validate section data
        $section = $this->asObject($dataData->section);
        $this->assertEquals($this->testSectionId, $section->id, 'Section ID mismatch');
        $this->assertTrue(property_exists($section, 'name'), 'Section does not have name property');
        $sectionStyle = $this->asObject($section->style, 'Section style is null');
        $this->assertEquals(self::DEFAULT_STYLE_ID_1, $sectionStyle->id, 'Section style ID mismatch');
        
        // Validate fields array (may be empty depending on the style)
        $this->assertIsArray($dataData->fields, 'Fields is not an array');

        // Mobile rendering plan 6.4: every section field carries a backend-derived
        // `scope` that the CMS groups by; it is computed from translatability
        // (translatable) and the platform prefix via the single backend derivation.
        foreach ($dataData->fields as $field) {
            $fieldObj = $this->asObject($field);
            $this->assertTrue(property_exists($fieldObj, 'scope'), 'Section field is missing the scope property');
            $this->assertTrue(property_exists($fieldObj, 'translatable'), 'Section field is missing the translatable property');
            $name = $this->asString($fieldObj->name, 'Section field name must be a string');
            $translatable = $fieldObj->translatable === true;
            $expectedScope = StyleRepository::deriveFieldScope($name, $translatable);
            $this->assertSame($expectedScope, $fieldObj->scope, "Scope for section field '{$name}' (translatable=" . ($translatable ? '1' : '0') . ") must match the central derivation");
        }

        // Validate languages array (may be empty if no translations exist)
        $this->assertIsArray($dataData->languages, 'Languages is not an array');
        
        // Validate against JSON schema
        $validationErrors = $this->jsonSchemaValidationService->validate($data, 'responses/admin/sections/section');
        $this->assertEmpty($validationErrors, 'Response does not match schema: ' . implode(', ', $validationErrors));
    }
    
    /**
     * Test validation errors when creating a page section
     */
    public function testCreatePageSectionValidationErrors(): void
    {
        // Get JWT token for authentication
        $token = $this->getAdminAccessToken();
        
        // Create invalid request data (missing required fields)
        $requestData = [
            // Missing styleId and position
        ];
        
        // Send request to create a page section
        $this->client->request(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/sections/create', $this->homePageId()),
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode($requestData)
        );

        $response = $this->client->getResponse();
        $responseContent = $response->getContent();
        
        // Debug: Log the actual response to understand the structure
        if ($response->getStatusCode() !== Response::HTTP_BAD_REQUEST) {
            $this->fail(sprintf(
                'Expected validation error (status %d) but got %d. Response: %s', 
                Response::HTTP_BAD_REQUEST, 
                $response->getStatusCode(), 
                $responseContent
            ));
        }

        // Check response (should be 400 Bad Request)
        $this->assertEquals(Response::HTTP_BAD_REQUEST, $response->getStatusCode());

        // Parse response data
        $data = $this->asObject(
            json_decode((string) $responseContent),
            'Response is not valid JSON: ' . (string) $responseContent
        );

        // The validation errors are in the 'validation.errors' field, not 'errors'
        $this->assertTrue(property_exists($data, 'validation'), 'Response does not have validation property');
        $validation = $this->asObject($data->validation);
        $this->assertTrue(property_exists($validation, 'errors'), 'Response does not have validation.errors property');
        $this->assertNotEmpty($validation->errors, 'No validation errors returned');
    }
    
    /**
     * Helper method to create a test section for child section tests (testCreateChildSection).
     * This is kept separate from the lifecycle page to avoid interference.
     */
    private function createTestSectionForChildTest(): void
    {
        if ($this->testSectionId) return; // Already created

        // Get JWT token for authentication
        $token = $this->getAdminAccessToken();
        
        // Create request data
        $requestData = [
            'styleId' => self::DEFAULT_STYLE_ID_1, 
            'position' => 999 // Add at the end to minimize disruption on 'home' page
        ];
        
        // Send request to create a page section on the 'home' page
        $this->client->request(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/sections/create', $this->homePageId()), // Uses 'home'
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode($requestData)
        );
        
        $response = $this->client->getResponse();
        if ($response->getStatusCode() === Response::HTTP_CREATED) {
            $data = json_decode((string) $response->getContent());
            if ($data instanceof \stdClass && property_exists($data, 'data') && $data->data instanceof \stdClass && property_exists($data->data, 'id')) {
                 $this->testSectionId = $this->asInt($data->data->id);
            } else {
                $this->fail('Failed to create test section for child test: ID missing in response.');
            }
        } else {
            $this->fail('Failed to create test section for child test: ' . $response->getContent());
        }
    }
    
    /**
     * Clean up after tests
     */
    protected function tearDown(): void
    {
        // Clean up the section created by createTestSectionForChildTest if it exists
        if ($this->testSectionId) {
            $token = $this->getAdminAccessToken();
            // Use the correct delete route for sections
            $this->client->request(
                'DELETE',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $this->homePageId(), $this->testSectionId),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]
            );
            // We don't strictly check the response here, as it's just a cleanup attempt.
            $this->testSectionId = null;
        }
        parent::tearDown();
    }

    /**
     * Test updating a section with content and property fields
     * @group admin
     * @group section-update
     */
    public function testUpdateSection(): void
    {
        $token = $this->getAdminAccessToken();
        $pageId = $this->homePageId();
        
        // Create a test section first
        $this->client->request(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/sections/create', $pageId),
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['styleId' => self::DEFAULT_STYLE_ID_1, 'position' => 0])
        );
        
        $response = $this->client->getResponse();
        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), 'Failed to create test section');
        $createData = $this->decodeArray();
        $sectionId = $this->asInt($this->jsonGet($createData, 'data', 'id'));
        
        try {
            // Update the section with field values only (no name change)
            $updateData = [
                'contentFields' => [
                    [
                        'fieldId' => self::TITLE_FIELD_ID,
                        'languageId' => 1,
                        'value' => 'Updated content text'
                    ]
                ],
                'propertyFields' => [
                    [
                        'fieldId' => self::CSS_FIELD_ID,
                        'value' => 'Updated property value'
                    ],
                    [
                        'fieldId' => self::CLOSABLE_FIELD_ID,
                        'value' => true
                    ]
                ]
            ];
            
            $this->client->request(
                'PUT',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $sectionId),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
                (string) json_encode($updateData)
            );
            
            $response = $this->client->getResponse();
            $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), 'Failed to update section: ' . $response->getContent());
            
            $responseData = $this->decodeArray();
            $this->assertArrayHasKey('data', $responseData);
            $dataArr = $this->asArray($responseData['data']);
            $this->assertArrayHasKey('section', $dataArr);
            // Name should not have changed since we didn't provide sectionName
            $this->assertNotEquals('updated-test-section', $this->jsonGet($dataArr, 'section', 'name'));
            
            // Verify the section was actually updated by getting it again
            $this->client->request(
                'GET',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $sectionId),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]
            );
            
            $getResponse = $this->client->getResponse();
            $this->assertSame(Response::HTTP_OK, $getResponse->getStatusCode(), 'Failed to get updated section');
            
            $getData = $this->decodeArray();
            // Verify the name hasn't changed
            $this->assertNotEquals('updated-test-section', $this->jsonGet($getData, 'data', 'section', 'name'));
            
        } finally {
            // Clean up - delete the test section
            $this->client->request(
                'DELETE',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $sectionId),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]
            );
                 }
     }

    /**
     * Test updating a section name specifically
     * @group admin
     * @group section-update-name
     */
    public function testUpdateSectionName(): void
    {
        $token = $this->getAdminAccessToken();
        $pageId = $this->homePageId();
        
        // Create a test section first
        $this->client->request(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/sections/create', $pageId),
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['styleId' => self::DEFAULT_STYLE_ID_1, 'position' => 0])
        );
        
        $response = $this->client->getResponse();
        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), 'Failed to create test section');
        $createData = $this->decodeArray();
        $sectionId = $this->asInt($this->jsonGet($createData, 'data', 'id'));
        
        // Get the original section to check the initial name
        $this->client->request(
            'GET',
            sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $sectionId),
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]
        );
        
        $getResponse = $this->client->getResponse();
        $this->assertSame(Response::HTTP_OK, $getResponse->getStatusCode(), 'Failed to get initial section');
        $initialData = $this->decodeArray();
        $originalName = $this->jsonGet($initialData, 'data', 'section', 'name');
        
        try {
            // Update the section name specifically
            $updateData = [
                'sectionName' => 'qa-updated-test-section-name',
                'contentFields' => [],
                'propertyFields' => []
            ];
            
            $this->client->request(
                'PUT',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $sectionId),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
                (string) json_encode($updateData)
            );
            
            $response = $this->client->getResponse();
            $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), 'Failed to update section name: ' . $response->getContent());
            
            $responseData = $this->decodeArray();
            $this->assertArrayHasKey('data', $responseData);
            $dataArr = $this->asArray($responseData['data']);
            $this->assertArrayHasKey('section', $dataArr);
            $this->assertSame('qa-updated-test-section-name', $this->jsonGet($dataArr, 'section', 'name'));
            
            // Verify the section name was actually updated by getting it again
            $this->client->request(
                'GET',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $sectionId),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]
            );
            
            $getResponse = $this->client->getResponse();
            $this->assertSame(Response::HTTP_OK, $getResponse->getStatusCode(), 'Failed to get updated section');
            
            $getData = $this->decodeArray();
            $this->assertSame('qa-updated-test-section-name', $this->jsonGet($getData, 'data', 'section', 'name'));
            $this->assertNotEquals($originalName, $this->jsonGet($getData, 'data', 'section', 'name'), 'Section name should have changed from original');
            
        } finally {
            // Clean up - delete the test section
            $this->client->request(
                'DELETE',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $sectionId),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]
            );
                 }
     }

    /**
     * Test updating a section with invalid field IDs that don't belong to the style
     * @group admin
     * @group section-update-validation
     */
    public function testUpdateSectionWithInvalidFields(): void
    {
        $token = $this->getAdminAccessToken();
        $pageId = $this->homePageId();
        
        // Create a test section first
        $this->client->request(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/sections/create', $pageId),
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['styleId' => self::DEFAULT_STYLE_ID_1, 'position' => 0])
        );
        
        $response = $this->client->getResponse();
        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), 'Failed to create test section');
        
        $responseData = $this->decodeArray();
        $sectionId = $this->asInt($this->jsonGet($responseData, 'data', 'id'));
        
        try {
            // Try to update the section with invalid field IDs (fields that don't belong to the style)
            $updateData = [
                'contentFields' => [
                    [
                        'fieldId' => 999, // Non-existent field ID
                        'languageId' => 1,
                        'value' => 'This should fail'
                    ]
                ],
                'propertyFields' => [
                    [
                        'fieldId' => 998, // Another non-existent field ID
                        'value' => 'This should also fail'
                    ]
                ]
            ];
            
            $this->client->request(
                'PUT',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $sectionId),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
                (string) json_encode($updateData)
            );
            
            $response = $this->client->getResponse();
            $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), 'Should have failed with invalid field IDs');
            
            $responseData = $this->decodeArray();
            $this->assertArrayHasKey('error', $responseData, 'Response should have error key');
            $this->assertSame('fields_not_in_style', $responseData['error']);
            $this->assertStringContainsString('do not belong to style', $this->asString($responseData['message']), 'Error message should mention invalid fields');
        } finally {
            // Clean up: delete the test section
            $this->client->request(
                'DELETE',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $sectionId),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]
            );
        }
    }

    /**
     * Test exporting all sections from a page
     * @group admin
     * @group section-export
     */
    public function testExportPageSections(): void
    {
        $token = $this->getAdminAccessToken();
        $pageId = $this->homePageId();
        
        // Create a test section first
        $this->client->request(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/sections/create', $pageId),
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['styleId' => self::DEFAULT_STYLE_ID_1, 'position' => 1])
        );
        
        $response = $this->client->getResponse();
        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), 'Failed to create test section');
        $createData = $this->decodeArray();
        $sectionId = $this->asInt($this->jsonGet($createData, 'data', 'id'));
        
        try {
            // Export sections from the page
            $this->client->request(
                'GET',
                sprintf('/cms-api/v1/admin/pages/%d/sections/export', $pageId),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]
            );
            
            $response = $this->client->getResponse();
            $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), 'Failed to export page sections: ' . $response->getContent());
            
            $responseData = $this->decodeArray();
            $this->assertArrayHasKey('data', $responseData);
            $dataArr = $this->asArray($responseData['data']);
            $this->assertArrayHasKey('sectionsData', $dataArr);
            
            // The export is a section bundle (data.sectionsData): the envelope around the section nodes.
            $bundle = $this->asArray($dataArr['sectionsData']);
            $this->assertSame(BundleEnvelope::FORMAT_SECTION, $bundle['format'] ?? null);
            $this->assertSame(BundleEnvelope::VERSION, $bundle['version'] ?? null);
            $sectionsData = $this->asList($bundle['sections'] ?? null);
            $this->assertNotEmpty($sectionsData, 'Export should contain at least one section');
            
            // Verify the minimized export shape (docs/section-export-import.md): section_name + style_name are
            // always present; properties, texts and children are omitted when empty.
            foreach ($sectionsData as $sectionDataRaw) {
                $sectionData = $this->asArray($sectionDataRaw);
                $this->assertArrayHasKey('section_name', $sectionData);
                $this->assertArrayHasKey('style_name', $sectionData);
                foreach (['properties', 'texts', 'children'] as $key) {
                    if (array_key_exists($key, $sectionData)) {
                        $this->assertIsArray($sectionData[$key], "$key is a map or a list.");
                    }
                }
                $this->assertArrayNotHasKey('fields', $sectionData, 'A section node holds properties and texts, no "fields".');
            }
            
        } finally {
            // Clean up - delete the test section
            $this->client->request(
                'DELETE',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $sectionId),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]
            );
        }
    }

    /**
     * Test exporting a specific section with its children
     * @group admin
     * @group section-export
     */
    public function testExportSection(): void
    {
        $token = $this->getAdminAccessToken();
        $pageId = $this->homePageId();
        
        // Create a parent section first
        $this->client->request(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/sections/create', $pageId),
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['styleId' => self::DEFAULT_STYLE_ID_1, 'position' => 1])
        );
        
        $response = $this->client->getResponse();
        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), 'Failed to create parent section');
        $createData = $this->decodeArray();
        $parentSectionId = $this->asInt($this->jsonGet($createData, 'data', 'id'));
        
        try {
            // Export the specific section
            $this->client->request(
                'GET',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d/export', $pageId, $parentSectionId),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]
            );
            
            $response = $this->client->getResponse();
            $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), 'Failed to export section: ' . $response->getContent());
            
            $responseData = $this->decodeArray();
            $this->assertArrayHasKey('data', $responseData);
            $dataArr = $this->asArray($responseData['data']);
            $this->assertArrayHasKey('sectionsData', $dataArr);
            
            $bundle = $this->asArray($dataArr['sectionsData']);
            $this->assertSame(BundleEnvelope::FORMAT_SECTION, $bundle['format'] ?? null);
            $this->assertSame(BundleEnvelope::VERSION, $bundle['version'] ?? null);
            $sectionsData = $this->asList($bundle['sections'] ?? null);
            $this->assertNotEmpty($sectionsData, 'Export should contain the section');
            
            // Verify the minimized export shape (docs/section-export-import.md).
            $sectionData = $this->asArray($sectionsData[0]);
            $this->assertArrayHasKey('section_name', $sectionData);
            $this->assertArrayHasKey('style_name', $sectionData);
            foreach (['properties', 'texts', 'children'] as $key) {
                if (array_key_exists($key, $sectionData)) {
                    $this->assertIsArray($sectionData[$key], "$key is a map or a list.");
                }
            }
            $this->assertArrayNotHasKey('fields', $sectionData, 'A section node holds properties and texts, no "fields".');
            
        } finally {
            // Clean up - delete the test section
            $this->client->request(
                'DELETE',
                sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $parentSectionId),
                [],
                [],
                ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]
            );
        }
    }

    /**
     * Test importing sections to a page
     * @group admin
     * @group section-import
     */
    public function testImportSectionsToPage(): void
    {
        $token = $this->getAdminAccessToken();
        $pageId = $this->homePageId();
        
        // Prepare test sections data for import: the nodes of a 3.0 section bundle
        $sectionsData = [
            [
                'section_name' => 'qa-imported-test-section',
                'style_name' => 'alert', // Seeded style with a translatable 'content' field
                'texts' => [
                    'content' => ['en-GB' => 'Test Title'],
                ],
                'children' => [],
            ],
        ];
        
        // Import sections to the page
        $this->client->request(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/sections/import', $pageId),
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['format' => BundleEnvelope::FORMAT_SECTION, 'version' => BundleEnvelope::VERSION, 'sections' => $sectionsData])
        );
        
        $response = $this->client->getResponse();
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), 'Failed to import sections to page: ' . $response->getContent());
        
        $responseData = $this->decodeArray();
        $this->assertArrayHasKey('data', $responseData);
        $dataArr = $this->asArray($responseData['data']);
        $this->assertArrayHasKey('importedSections', $dataArr);
        $importedSections = $this->asList($dataArr['importedSections']);
        $this->assertNotEmpty($importedSections);
        
        $importedSection = $this->asArray($importedSections[0]);
        $this->assertArrayHasKey('id', $importedSection);
        $this->assertArrayHasKey('section_name', $importedSection);
        // The importer appends a "-{timestamp}" suffix for uniqueness (see SectionImporter::importSections).
        $this->assertStringStartsWith('qa-imported-test-section', $this->asString($importedSection['section_name']));
        
        // Clean up - delete the imported section
        $sectionId = $this->asInt($importedSection['id']);
        $this->client->request(
            'DELETE',
            sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $sectionId),
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]
        );
    }

    /**
     * A text of a section node is one string per locale. The shape of SelfHelp 1, an entry that is an object with
     * `content` and `meta`, is refused by the request schema like any other value that is not a string.
     * @group admin
     * @group section-import
     */
    public function testImportRefusesTheObjectShapeOfATextEntry(): void
    {
        $answer = $this->importRefusalOf(['content' => ['en-GB' => ['content' => 'Test Title', 'meta' => null]]]);

        $this->assertStringContainsString('en-GB', $answer, 'The refusal names the entry.');
    }

    /**
     * A text that is not a string (null, a number, a list, an empty object) is refused as well: there is no text to import.
     * @group admin
     * @group section-import
     */
    public function testImportRefusesATextThatIsNotAString(): void
    {
        foreach ([['en-GB' => null], ['en-GB' => 5], ['en-GB' => ['a']], ['en-GB' => new \stdClass()]] as $locales) {
            $this->importRefusalOf(['content' => $locales]);
        }
    }

    /**
     * Post one `alert` section with the given texts to the import of the home page, expect the refusal of the request
     * schema (code `request_invalid`, the schema and its errors in the answer) and return the raw answer.
     *
     * @param array<string, mixed> $texts
     */
    private function importRefusalOf(array $texts): string
    {
        $token = $this->getAdminAccessToken();

        $this->client->request(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/sections/import', $this->homePageId()),
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'],
            (string) json_encode([
                'format' => BundleEnvelope::FORMAT_SECTION,
                'version' => BundleEnvelope::VERSION,
                'sections' => [[
                    'section_name' => 'qa-import-entry-shape',
                    'style_name' => 'alert',
                    'texts' => $texts,
                    'children' => [],
                ]],
            ])
        );

        $response = $this->client->getResponse();
        $this->assertGreaterThanOrEqual(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), 'The import must be refused: ' . $response->getContent());
        $this->assertSame('request_invalid', $this->decodeArray()['error'] ?? null, 'The request schema refused it: ' . $response->getContent());
        $answer = (string) $response->getContent();
        $this->assertStringContainsString('requests\/section\/import_sections', $answer, 'The answer names the refusing schema.');

        return $answer;
    }
}