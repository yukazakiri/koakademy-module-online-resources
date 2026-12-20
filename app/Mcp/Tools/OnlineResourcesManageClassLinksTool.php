<?php

declare(strict_types=1);

namespace Modules\OnlineResources\Mcp\Tools;

use App\Mcp\Attributes\ReadOnlyActions;
use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use App\Models\Classes;
use App\Models\School;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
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
use Modules\OnlineResources\Models\OnlineResourceLink;
use Modules\OnlineResources\Scopes\ClassResourceScope;
use Modules\OnlineResources\Services\OnlineResourceService;

#[Name('online-resources-manage-class-links-tool')]
#[Description('List, create, update, or delete class-scoped online resource categories and links for classes assigned to the authenticated faculty member.')]
#[IsDestructive]
#[IsIdempotent]
#[ReadOnlyActions(['list'])]
final class OnlineResourcesManageClassLinksTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleFaculty();
    }

    public function handle(Request $request): ResponseFactory
    {
        $rawAction = mb_strtolower((string) $request->get('action', 'list'));

        if ($rawAction === 'list') {
            ['user' => $user, 'faculty' => $faculty] = $this->requireFaculty($request);
            $school = $this->school();
        } else {
            ['user' => $user, 'faculty' => $faculty] = $this->requireFacultyWrite($request);
            $school = $this->school(forMutation: true);
        }

        $safeUrlRule = static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }

            if (! is_string($value) || ! OnlineResourceService::isSafeHttpUrl($value)) {
                $fail('The resource URL must be a valid http:// or https:// web address.');
            }
        };

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['list', 'create', 'update', 'delete'])],
            'class_id' => ['required', 'integer', 'min:1'],
            'target' => ['nullable', 'string', Rule::in(['link', 'category'])],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'link_id' => ['nullable', 'integer', 'min:1'],
            'name' => ['nullable', 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:120', 'regex:/^[a-zA-Z0-9\s\-_]+$/'],
            'title' => ['nullable', 'string', 'max:160'],
            'url' => ['nullable', 'string', 'max:2048', $safeUrlRule],
            'description' => ['nullable', 'string', 'max:500'],
            'hero_tagline' => ['nullable', 'string', 'max:300'],
            'icon' => ['nullable', 'string', 'max:60'],
            'accent_color' => ['nullable', 'string', 'max:40'],
            'badge_text' => ['nullable', 'string', 'max:40'],
            'visibility' => ['nullable', 'string', Rule::in(OnlineResourceVisibility::valuesForScope('class'))],
            'audience' => ['nullable', 'string', Rule::enum(OnlineResourceAudience::class)],
            'is_featured' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'opens_in_new_tab' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $class = Classes::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->findOrFail((int) $validated['class_id']);

        $this->assertFacultyOwnsClass($faculty, $class, $school);

        if (! $this->classScope()->isEnabledForOwner($class)) {
            throw new AuthorizationException('Online resources are disabled for this class.');
        }

        $action = (string) $validated['action'];
        $target = (string) ($validated['target'] ?? 'link');
        $service = $this->resourceService();

        if ($action === 'list') {
            $categories = $service->serializedForOwner($class, onlyActive: false, includeAdminMeta: true);

            return Response::structured([
                'school_id' => $school->id,
                'class_id' => $class->id,
                'count' => count($categories),
                'categories' => $categories,
            ]);
        }

        if ($target === 'category') {
            return $this->handleCategoryMutation($request, $service, $school, $class, $user, $action, $validated);
        }

        return $this->handleLinkMutation($request, $service, $school, $class, $user, $action, $validated, $safeUrlRule);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'create', 'update', 'delete'])->required()->description('Class resource operation to perform.'),
            'class_id' => $schema->integer()->min(1)->required()->description('Assigned class ID owned by the authenticated faculty member.'),
            'target' => $schema->string()->enum(['link', 'category'])->description('Whether to manage a class link (default) or a class category.'),
            'category_id' => $schema->integer()->min(1)->description('Class category ID (required for link create and category update/delete; optional destination category for link update).'),
            'link_id' => $schema->integer()->min(1)->description('Class link ID (required for link update/delete).'),
            'name' => $schema->string()->max(120)->description('Category name (when target="category").'),
            'slug' => $schema->string()->max(120)->description('Category slug (when target="category").'),
            'title' => $schema->string()->max(160)->description('Link title (when target="link").'),
            'url' => $schema->string()->max(2048)->description('Safe http:// or https:// destination URL (when target="link").'),
            'description' => $schema->string()->max(500)->description('Category or link description.'),
            'hero_tagline' => $schema->string()->max(300)->description('Optional category hero tagline.'),
            'icon' => $schema->string()->max(60)->description('Icon identifier.'),
            'accent_color' => $schema->string()->max(40)->description('Accent color swatch or hex (when target="category").'),
            'badge_text' => $schema->string()->max(40)->description('Optional short badge text (when target="link").'),
            'visibility' => $schema->string()->enum(['public', 'enrolled_only', 'authenticated'])->description('Class category visibility.'),
            'audience' => $schema->string()->enum(['all', 'students', 'faculty'])->description('Class category audience.'),
            'is_featured' => $schema->boolean()->description('Highlight as featured link.'),
            'is_active' => $schema->boolean()->description('Whether the category or link is active.'),
            'opens_in_new_tab' => $schema->boolean()->description('Open link in a new browser tab.'),
            'sort_order' => $schema->integer()->min(0)->description('Display sort order on create.'),
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function handleCategoryMutation(
        Request $request,
        OnlineResourceService $service,
        School $school,
        Classes $class,
        User $user,
        string $action,
        array $validated,
    ): ResponseFactory {
        if ($action === 'create') {
            $required = $request->validate([
                'name' => ['required', 'string', 'min:1', 'max:120'],
            ]);

            $category = $service->createCategory($class, array_merge($validated, [
                'name' => $required['name'],
            ]), $user);

            return Response::structured([
                'success' => true,
                'action' => 'create',
                'target' => 'category',
                'school_id' => $school->id,
                'class_id' => $class->id,
                'category' => $service->serializeCategory($category, onlyActiveLinks: false, includeAdminMeta: true, owner: $class),
            ]);
        }

        $target = $request->validate([
            'category_id' => ['required', 'integer', 'min:1'],
        ]);

        $category = $this->findClassCategory($school, $class, (int) $target['category_id']);

        if ($action === 'update') {
            $payload = [];
            foreach ([
                'name',
                'slug',
                'description',
                'hero_tagline',
                'icon',
                'accent_color',
                'visibility',
                'audience',
                'is_active',
            ] as $field) {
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
                'target' => 'category',
                'school_id' => $school->id,
                'class_id' => $class->id,
                'category' => $service->serializeCategory($updated, onlyActiveLinks: false, includeAdminMeta: true, owner: $class),
            ]);
        }

        $deletedId = $category->id;
        $service->deleteCategory($category);

        return Response::structured([
            'success' => true,
            'action' => 'delete',
            'target' => 'category',
            'school_id' => $school->id,
            'class_id' => $class->id,
            'deleted_category_id' => $deletedId,
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function handleLinkMutation(
        Request $request,
        OnlineResourceService $service,
        School $school,
        Classes $class,
        User $user,
        string $action,
        array $validated,
        Closure $safeUrlRule,
    ): ResponseFactory {
        if ($action === 'create') {
            $required = $request->validate([
                'category_id' => ['required', 'integer', 'min:1'],
                'title' => ['required', 'string', 'min:1', 'max:160'],
                'url' => ['required', 'string', 'max:2048', $safeUrlRule],
            ]);

            $category = $this->findClassCategory($school, $class, (int) $required['category_id']);
            $link = $service->createLink($category, array_merge($validated, [
                'title' => $required['title'],
                'url' => $required['url'],
            ]), $user);

            return Response::structured([
                'success' => true,
                'action' => 'create',
                'target' => 'link',
                'school_id' => $school->id,
                'class_id' => $class->id,
                'link' => $service->serializeLink($link, includeAdminMeta: true, category: $category),
            ]);
        }

        $target = $request->validate([
            'link_id' => ['required', 'integer', 'min:1'],
        ]);

        $link = $this->findClassLink($school, $class, (int) $target['link_id']);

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
                // Verify destination category belongs strictly to this class and school before moving.
                $destinationCategory = $this->findClassCategory($school, $class, (int) $validated['category_id']);
                $payload['category_id'] = $destinationCategory->id;
            }

            $updated = $service->updateLink($link, $payload);

            return Response::structured([
                'success' => true,
                'action' => 'update',
                'target' => 'link',
                'school_id' => $school->id,
                'class_id' => $class->id,
                'link' => $service->serializeLink($updated, includeAdminMeta: true, category: $destinationCategory),
            ]);
        }

        $deletedId = $link->id;
        $service->deleteLink($link);

        return Response::structured([
            'success' => true,
            'action' => 'delete',
            'target' => 'link',
            'school_id' => $school->id,
            'class_id' => $class->id,
            'deleted_link_id' => $deletedId,
        ]);
    }

    private function findClassCategory(School $school, Classes $class, int $categoryId): OnlineResourceCategory
    {
        return OnlineResourceCategory::withoutSchoolScope()
            ->where('id', $categoryId)
            ->where('school_id', $school->id)
            ->forOwner('class', (int) $class->id)
            ->firstOrFail();
    }

    private function findClassLink(School $school, Classes $class, int $linkId): OnlineResourceLink
    {
        return OnlineResourceLink::withoutSchoolScope()
            ->with('category')
            ->where('id', $linkId)
            ->where('school_id', $school->id)
            ->whereHas('category', static function ($query) use ($school, $class): void {
                $query->where('school_id', $school->id)
                    ->where('owner_type', 'class')
                    ->where('owner_id', (int) $class->id);
            })
            ->firstOrFail();
    }

    private function resourceService(): OnlineResourceService
    {
        return app(OnlineResourceService::class);
    }

    private function classScope(): ClassResourceScope
    {
        return app(ClassResourceScope::class);
    }
}
