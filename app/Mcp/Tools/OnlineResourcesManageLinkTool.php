<?php

declare(strict_types=1);

namespace Modules\OnlineResources\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use App\Models\School;
use Closure;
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
use Modules\OnlineResources\Models\OnlineResourceCategory;
use Modules\OnlineResources\Models\OnlineResourceLink;
use Modules\OnlineResources\Services\OnlineResourceService;

#[Name('online-resources-manage-link-tool')]
#[Description('Create, update, or delete school-scoped online resource links within the active school.')]
#[IsDestructive]
#[IsIdempotent]
final class OnlineResourcesManageLinkTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(['online-resources.manage']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdminWrite($request);
        $this->requirePermission(
            $user,
            'online-resources.manage',
            'You are not permitted to manage school online resource links.',
        );

        $school = $this->school(forMutation: true);

        $safeUrlRule = static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }

            if (! is_string($value) || ! OnlineResourceService::isSafeHttpUrl($value)) {
                $fail('The resource URL must be a valid http:// or https:// web address.');
            }
        };

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['create', 'update', 'delete'])],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'link_id' => ['nullable', 'integer', 'min:1'],
            'title' => ['nullable', 'string', 'max:160'],
            'url' => ['nullable', 'string', 'max:2048', $safeUrlRule],
            'description' => ['nullable', 'string', 'max:500'],
            'icon' => ['nullable', 'string', 'max:60'],
            'badge_text' => ['nullable', 'string', 'max:40'],
            'is_featured' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'opens_in_new_tab' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $action = (string) $validated['action'];
        $service = $this->resourceService();

        if ($action === 'create') {
            $required = $request->validate([
                'category_id' => ['required', 'integer', 'min:1'],
                'title' => ['required', 'string', 'min:1', 'max:160'],
                'url' => ['required', 'string', 'max:2048', $safeUrlRule],
            ]);

            $category = $this->findSchoolCategory($school, (int) $required['category_id']);
            $link = $service->createLink($category, array_merge($validated, [
                'title' => $required['title'],
                'url' => $required['url'],
            ]), $user);

            return Response::structured([
                'success' => true,
                'action' => 'create',
                'school_id' => $school->id,
                'link' => $service->serializeLink($link, includeAdminMeta: true, category: $category),
            ]);
        }

        $target = $request->validate([
            'link_id' => ['required', 'integer', 'min:1'],
        ]);

        $link = $this->findSchoolLink($school, (int) $target['link_id']);

        if ($action === 'update') {
            $payload = [];
            foreach ([
                'title',
                'url',
                'description',
                'icon',
                'badge_text',
                'is_featured',
                'is_active',
                'opens_in_new_tab',
            ] as $field) {
                if (array_key_exists($field, $validated)) {
                    $payload[$field] = $validated[$field];
                }
            }

            if (array_key_exists('title', $payload) && mb_trim((string) $payload['title']) === '') {
                $request->validate(['title' => ['required', 'string', 'min:1', 'max:160']]);
            }

            if (array_key_exists('url', $payload) && mb_trim((string) $payload['url']) === '') {
                $request->validate(['url' => ['required', 'string', 'max:2048', $safeUrlRule]]);
            }

            $destinationCategory = $link->category;
            if (array_key_exists('category_id', $validated) && $validated['category_id'] !== null) {
                // Verify destination category belongs to the active school before moving the link.
                $destinationCategory = $this->findSchoolCategory($school, (int) $validated['category_id']);
                $payload['category_id'] = $destinationCategory->id;
            }

            $updated = $service->updateLink($link, $payload);

            return Response::structured([
                'success' => true,
                'action' => 'update',
                'school_id' => $school->id,
                'link' => $service->serializeLink($updated, includeAdminMeta: true, category: $destinationCategory),
            ]);
        }

        $deletedId = $link->id;
        $service->deleteLink($link);

        return Response::structured([
            'success' => true,
            'action' => 'delete',
            'school_id' => $school->id,
            'deleted_link_id' => $deletedId,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['create', 'update', 'delete'])->required()->description('Link operation to perform.'),
            'category_id' => $schema->integer()->min(1)->description('School category ID (required for create; optional destination category for update).'),
            'link_id' => $schema->integer()->min(1)->description('School link ID (required for update and delete).'),
            'title' => $schema->string()->max(160)->description('Link title (required for create).'),
            'url' => $schema->string()->max(2048)->description('Safe http:// or https:// destination URL (required for create).'),
            'description' => $schema->string()->max(500)->description('Link description.'),
            'icon' => $schema->string()->max(60)->description('Optional icon identifier.'),
            'badge_text' => $schema->string()->max(40)->description('Optional short badge text.'),
            'is_featured' => $schema->boolean()->description('Highlight as featured link.'),
            'is_active' => $schema->boolean()->description('Whether the link is active.'),
            'opens_in_new_tab' => $schema->boolean()->description('Open link in a new browser tab.'),
            'sort_order' => $schema->integer()->min(0)->description('Display sort order on create.'),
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

    private function findSchoolLink(School $school, int $linkId): OnlineResourceLink
    {
        return OnlineResourceLink::withoutSchoolScope()
            ->with('category')
            ->where('id', $linkId)
            ->where('school_id', $school->id)
            ->whereHas('category', static function ($query) use ($school): void {
                $query->where('school_id', $school->id)
                    ->where('owner_type', 'school')
                    ->where('owner_id', (int) $school->id);
            })
            ->firstOrFail();
    }

    private function resourceService(): OnlineResourceService
    {
        return app(OnlineResourceService::class);
    }
}
