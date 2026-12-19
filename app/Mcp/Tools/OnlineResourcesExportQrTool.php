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
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\OnlineResources\Models\OnlineResourceCategory;
use Modules\OnlineResources\Models\OnlineResourceLink;
use Modules\OnlineResources\Services\OnlineResourceQrService;

#[Name('online-resources-export-qr-tool')]
#[Description('Return permanent QR URLs, SVG/PNG export routes, and optional inline SVG markup for the school hub, a school category, or a school link.')]
#[IsReadOnly]
final class OnlineResourcesExportQrTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(['online-resources.export-qr']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);
        $this->requirePermission(
            $user,
            'online-resources.export-qr',
            'You are not permitted to export online resource QR codes.',
        );

        $school = $this->school();

        $validated = $request->validate([
            'target_type' => ['required', 'string', Rule::in(['hub', 'category', 'link'])],
            'target_id' => ['nullable', 'integer', 'min:1'],
            'include_svg' => ['nullable', 'boolean'],
            'size' => ['nullable', 'integer', 'min:120', 'max:1024'],
        ]);

        $targetType = (string) $validated['target_type'];
        $includeSvg = (bool) ($validated['include_svg'] ?? false);
        $size = (int) ($validated['size'] ?? 320);
        $qr = $this->qrService();

        if ($targetType === 'hub') {
            $hubUrl = $qr->schoolHubUrl($school);
            $payload = [
                'school_id' => $school->id,
                'target_type' => 'hub',
                'target_id' => $school->id,
                'short_url' => $hubUrl,
                'direct_qr_url' => $hubUrl,
                'qr_svg_url' => route('administrators.online-resources.hub.qr.svg'),
                'qr_png_url' => route('administrators.online-resources.hub.qr.png'),
                'sheet_pdf_url' => route('administrators.online-resources.sheet.pdf'),
            ];

            if ($includeSvg) {
                $payload['svg'] = $qr->generateSvg($hubUrl, $size);
            }

            return Response::structured($payload);
        }

        $target = $request->validate([
            'target_id' => ['required', 'integer', 'min:1'],
        ]);
        $targetId = (int) $target['target_id'];

        if ($targetType === 'category') {
            $category = $this->findSchoolCategory($school, $targetId);
            $shortUrl = $qr->categoryUrl($category);

            $payload = [
                'school_id' => $school->id,
                'target_type' => 'category',
                'target_id' => $category->id,
                'name' => $category->name,
                'short_code' => $category->short_code,
                'short_url' => $shortUrl,
                'direct_qr_url' => $shortUrl,
                'page_url' => $qr->categoryPageUrl($category, $school),
                'qr_svg_url' => route('administrators.online-resources.categories.qr.svg', ['category' => $category->id]),
                'qr_png_url' => route('administrators.online-resources.categories.qr.png', ['category' => $category->id]),
                'poster_pdf_url' => route('administrators.online-resources.categories.poster.pdf', ['category' => $category->id]),
            ];

            if ($includeSvg) {
                $payload['svg'] = $qr->generateSvg($shortUrl, $size);
            }

            return Response::structured($payload);
        }

        $link = $this->findSchoolLink($school, $targetId);
        $directQrUrl = $qr->directLinkQrUrl($link);

        $payload = [
            'school_id' => $school->id,
            'target_type' => 'link',
            'target_id' => $link->id,
            'category_id' => $link->category_id,
            'title' => $link->title,
            'short_code' => $link->short_code,
            'short_url' => $qr->linkUrl($link),
            'direct_qr_url' => $directQrUrl,
            'destination_url' => $link->url,
            'qr_svg_url' => route('administrators.online-resources.links.qr.svg', ['link' => $link->id]),
            'qr_png_url' => route('administrators.online-resources.links.qr.png', ['link' => $link->id]),
        ];

        if ($includeSvg) {
            $payload['svg'] = $qr->generateSvg($directQrUrl, $size);
        }

        return Response::structured($payload);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'target_type' => $schema->string()->enum(['hub', 'category', 'link'])->required()->description('QR target type within the active school.'),
            'target_id' => $schema->integer()->min(1)->description('Category or link ID (required when target_type is category or link).'),
            'include_svg' => $schema->boolean()->description('When true, include the rendered SVG XML markup.'),
            'size' => $schema->integer()->min(120)->max(1024)->description('SVG pixel size (120-1024, default 320).'),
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

    private function qrService(): OnlineResourceQrService
    {
        return app(OnlineResourceQrService::class);
    }
}
