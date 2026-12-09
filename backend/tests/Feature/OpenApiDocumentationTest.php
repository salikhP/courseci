<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class OpenApiDocumentationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_exported_contract_matches_runtime_documentation(): void
    {
        Gate::define('viewApiDocs', fn (?User $user): bool => true);
        $exportedContract = json_decode(
            (string) file_get_contents(base_path('docs/openapi.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->getJson('/docs/api.json')
            ->assertOk()
            ->assertExactJson($exportedContract);
    }

    public function test_gradebook_contract_documents_progress_objects_and_protected_routes(): void
    {
        $contract = json_decode((string) file_get_contents(base_path('docs/openapi.json')), true, flags: JSON_THROW_ON_ERROR);
        $properties = $contract['components']['schemas']['GradebookStudentResource']['properties'];

        $this->assertSame('array', $properties['items']['type']);
        $this->assertSame('object', $properties['progress']['type']);
        $this->assertSame('string', $properties['progress']['properties']['earned_score']['type']);
        $this->assertSame(['number', 'null'], $properties['progress']['properties']['average_percent']['type']);
        $this->assertSame([['bearerToken' => []], ['sessionCookie' => []]],
            $contract['paths']['/api/v1/courses/{course}/progress']['get']['security']);
    }
}
