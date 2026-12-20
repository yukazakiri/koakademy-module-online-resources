<?php

declare(strict_types=1);

namespace Modules\OnlineResources\Mcp\Prompts;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('online-resources-curate-hub-prompt')]
#[Description('Audit and organize school or class online resource categories, links, visibility, and QR codes.')]
final class OnlineResourcesCurateHubPrompt extends Prompt
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->isModuleMcpAvailable()
            && ($this->canRegisterForModuleAdmin('online-resources.view') || $this->canRegisterForModuleFaculty());
    }

    /**
     * @return list<Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument('scope', 'Target scope: "school" (admins) or "class" (faculty).', required: false),
            new Argument('goal', 'Specific curation goal (e.g. broken links audit, add semester resources, export QR).', required: false),
        ];
    }

    /**
     * @return list<Response>
     */
    public function handle(Request $request): array
    {
        $user = $this->requireRead($request);
        $scope = is_scalar($request->get('scope')) ? mb_strtolower(mb_trim((string) $request->get('scope'))) : ($user->isFaculty() ? 'class' : 'school');
        $goal = is_scalar($request->get('goal')) ? mb_trim((string) $request->get('goal')) : 'Audit active categories and links';

        $instructions = $scope === 'class'
            ? "1. List existing class links with `online-resources-manage-class-links-tool` (`action: \"list\"`) for the faculty member's assigned class.\n"
              ."2. Verify all external URLs use safe `https://` links and match enrolled-student visibility.\n"
              .'3. Propose additions/updates and confirm before running mutating actions.'
            : "1. Read `module://online-resources/hub-directory` or call `online-resources-list-hubs-tool` to inspect all categories, links, and active states.\n"
              ."2. Flag inactive, duplicate, or miscategorized links and propose clean updates.\n"
              .'3. Use `online-resources-manage-category-tool`, `online-resources-manage-link-tool`, or `online-resources-export-qr-tool` only after user confirmation for writes.';

        return [
            Response::text(
                "You are curating OnlineResources ({$scope} scope) in the caller's active school.\n\n"
                .$instructions
                ."\n\nGoal: {$goal}"
            )->asAssistant(),
        ];
    }
}
