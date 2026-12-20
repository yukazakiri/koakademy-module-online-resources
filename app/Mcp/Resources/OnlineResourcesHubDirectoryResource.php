<?php

declare(strict_types=1);

namespace Modules\OnlineResources\Mcp\Resources;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;
use Modules\OnlineResources\Services\OnlineResourceQrService;
use Modules\OnlineResources\Services\OnlineResourceService;

#[Name('online-resources-hub-directory')]
#[Uri('module://online-resources/hub-directory')]
#[MimeType('application/json')]
#[Description('Role-scoped JSON snapshot of active school online resource categories and published links for the caller\'s active school.')]
final class OnlineResourcesHubDirectoryResource extends Resource
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->isModuleMcpAvailable()
            && $this->canRegisterForPersonas(admin: true, faculty: true, student: true);
    }

    public function handle(Request $request): Response
    {
        $user = $this->requireRead($request);
        $school = $this->school();

        $categories = app(OnlineResourceService::class)->serializedForOwner(
            owner: $school,
            onlyActive: true,
            includeAdminMeta: $user->isMcpAdmin(),
            viewer: $user,
        );

        return Response::text((string) json_encode([
            'school_id' => $school->id,
            'school_name' => $school->name,
            'hub_url' => app(OnlineResourceQrService::class)->schoolHubUrl($school),
            'categories_count' => count($categories),
            'categories' => $categories,
            'generated_at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
