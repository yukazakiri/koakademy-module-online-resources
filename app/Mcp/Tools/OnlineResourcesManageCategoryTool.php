<?php

declare(strict_types=1);

namespace Modules\OnlineResources\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use App\Models\School;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Modules\OnlineResources\Enums\OnlineResourceAudience;
use Modules\OnlineResources\Enums\OnlineResourceVisibility;
use Modules\OnlineResources\Models\OnlineResourceCategory;
use Modules\OnlineResources\Services\OnlineResourceService;

#[Name('online-resources-manage-category-tool')]
#[Description('Create, update, or delete school-scoped online resource categories within the active school.')]
#[IsDestructive]
#[IsIdempotent]
final class OnlineResourcesManageCategoryTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin([
            'online-resources.manage',
            'Create:OnlineResourceCategory',
            'Update:OnlineResourceCategory',
            'Delete:OnlineResourceCategory',
        ]);
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdminWrite($request);
        $school = $this->school(forMutation: true);

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['create', 'update', 'delete'])],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'name' => ['nullable', 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:120', 'regex:/^[a-zA-Z0-9\s\-_]+$/'],
            'description' => ['nullable', 'string', 'max:500'],
            'hero_tagline' => ['nullable', 'string', 'max:300'],
            'icon' => ['nullable', 'string', 'max:60'],
            'accent_color' => ['nullable', 'string', 'max:40'],
            'visibility' => ['nullable', 'string', Rule::in(OnlineResourceVisibility::valuesForScope('school'))],
            'audience' => ['nullable', 'string', Rule::enum(OnlineResourceAudience::class)],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $action = (string) $validated['action'];
        $service = $this->resourceService();

        if ($action === 'create') {
            $this->requireAnyPermission(
                $user,
                ['online-resources.manage', 'Create:OnlineResourceCategory'],
                'You are not permitted to create school online resource categories.',
            );

            $createData = $request->validate([
                'name' => ['required', 'string', 'min:1', 'max:120'],
            ]);

            $payload = array_merge($validated, ['name' => $createData['name']]);
            $category = $service->createCategory($school, $payload, $user);

            return Response::structured([
                'success' => true,
                'action' => 'create',
                'school_id' => $school->id,
                'category' => $service->serializeCategory($category, onlyActiveLinks: false, includeAdminMeta: true, owner: $school),
            ]);
        }

        $target = $request->validate([
            'category_id' => ['required', 'integer', 'min:1'],
        ]);

        $category = $this->findSchoolCategory($school, (int) $target['category_id']);

        if ($action === 'update') {
            $this->requireAnyPermission(
                $user,
                ['online-resources.manage', 'Update:OnlineResourceCategory'],
                'You are not permitted to update school online resource categories.',
            );

            $updateFields = [
                'name',
                'slug',
                'description',
                'hero_tagline',
                'icon',
                'accent_color',
                'visibility',
                'audience',
                'is_active',
                'sort_order',
            ];

            $payload = [];
            foreach ($updateFields as $field) {
                if (array_key_exists($field, $validated)) {
                    $payload[$field] = $validated[$field];
                }
            }

            if (array_key_exists('name', $payload) && mb_trim((string) $payload['name']) === '') {
                $request->validate(['name' => ['required', 'string', 'min:1', 'max:120']]);
            }

            $updated = $service->updateCategory($category, $payload);

            return Response::structured([
                'success' => true,
                'action' => 'update',
                'school_id' => $school->id,
                'category' => $service->serializeCategory($updated, onlyActiveLinks: false, includeAdminMeta: true, owner: $school),
            ]);
        }

        $this->requireAnyPermission(
            $user,
            ['online-resources.manage', 'Delete:OnlineResourceCategory'],
            'You are not permitted to delete school online resource categories.',
        );

        $deletedId = $category->id;
        $service->deleteCategory($category);

        return Response::structured([
            'success' => true,
            'action' => 'delete',
            'school_id' => $school->id,
            'deleted_category_id' => $deletedId,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['create', 'update', 'delete'])->required()->description('Category operation to perform.'),
            'category_id' => $schema->integer()->min(1)->description('School category ID (required for update and delete).'),
            'name' => $schema->string()->max(120)->description('Category name (required for create).'),
            'slug' => $schema->string()->max(120)->description('Optional URL slug.'),
            'description' => $schema->string()->max(500)->description('Category description.'),
            'hero_tagline' => $schema->string()->max(300)->description('Optional hub hero tagline.'),
            'icon' => $schema->string()->max(60)->description('Category icon identifier.'),
            'accent_color' => $schema->string()->max(40)->description('Category accent color swatch or hex.'),
            'visibility' => $schema->string()->enum(['public', 'authenticated'])->description('Category visibility within the school.'),
            'audience' => $schema->string()->enum(['all', 'students', 'faculty'])->description('Intended audience.'),
            'is_active' => $schema->boolean()->description('Whether the category is published.'),
            'sort_order' => $schema->integer()->min(0)->description('Display sort order.'),
        ];
    }

    private function findSchoolCategory(School $school, int $categoryId): OnlineResourceCategory
    {
        return OnlineResourceCategory::withoutSchoolScope()
            ->where('id', $categoryId)
            ->where('school_id', $school->id)
            ->forOwner('school', (int) $school->id)
            ->firstOrFail();
    }

    private function resourceService(): OnlineResourceService
    {
        return app(OnlineResourceService::class);
    }
}
