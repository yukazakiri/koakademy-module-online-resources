<?php

declare(strict_types=1);

namespace Modules\OnlineResources\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\OnlineResources\Models\OnlineResourceCategory;
use Modules\OnlineResources\Models\OnlineResourceLink;
use Modules\OnlineResources\Services\OnlineResourceQrService;
use Modules\OnlineResources\Services\OnlineResourceService;

#[Name('online-resources-list-hubs-tool')]
#[Description('List school online resource hubs, categories, link counts, and permanent QR URLs within the active school.')]
#[IsReadOnly]
final class OnlineResourcesListHubsTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin([
            'online-resources.view',
            'online-resources.manage',
            'ViewAny:OnlineResourceCategory',
        ]);
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);
        $this->requireAnyPermission(
            $user,
            ['online-resources.view', 'online-resources.manage', 'ViewAny:OnlineResourceCategory'],
            'You are not permitted to view school online resources.',
        );

        $school = $this->school();

        $validated = $request->validate([
            'only_active' => ['nullable', 'boolean'],
            'include_links' => ['nullable', 'boolean'],
        ]);

        $onlyActive = (bool) ($validated['only_active'] ?? false);
        $includeLinks = (bool) ($validated['include_links'] ?? false);

        $service = $this->resourceService();
        $qr = $this->qrService();
        $categories = $service->categoriesForOwner($school, onlyActive: $onlyActive);

        $items = $categories->map(static function (OnlineResourceCategory $category) use ($includeLinks, $service, $qr, $school): array {
            $links = $category->relationLoaded('activeLinks')
                ? $category->activeLinks
                : $category->links;

            $row = [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,
                'short_code' => $category->short_code,
                'description' => $category->description,
                'visibility' => $category->visibility->value,
                'audience' => $category->audience->value,
                'is_active' => $category->is_active,
                'sort_order' => $category->sort_order,
                'scan_count' => $category->scan_count,
                'links_count' => $links->count(),
                'qr_url' => $qr->categoryUrl($category),
                'page_url' => $qr->categoryPageUrl($category, $school),
            ];

            if ($includeLinks) {
                $row['links'] = $links
                    ->map(static fn (OnlineResourceLink $link): array => $service->serializeLink($link, includeAdminMeta: true, category: $category))
                    ->values()
                    ->all();
            }

            return $row;
        })->values()->all();

        return Response::structured([
            'school_id' => $school->id,
            'school_name' => $school->name,
            'school_code' => $school->code,
            'hub_url' => $qr->schoolHubUrl($school),
            'count' => count($items),
            'categories' => $items,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'only_active' => $schema->boolean()->description('When true, return only active categories and active links.'),
            'include_links' => $schema->boolean()->description('When true, include serialized link items inside each category.'),
        ];
    }

    private function resourceService(): OnlineResourceService
    {
        return app(OnlineResourceService::class);
    }

    private function qrService(): OnlineResourceQrService
    {
        return app(OnlineResourceQrService::class);
    }
}
