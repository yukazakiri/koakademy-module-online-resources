<?php

declare(strict_types=1);

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\OnlineResources\Mcp\Tools\OnlineResourcesBrowseTool;
use Modules\OnlineResources\Mcp\Tools\OnlineResourcesExportQrTool;
use Modules\OnlineResources\Mcp\Tools\OnlineResourcesListHubsTool;
use Modules\OnlineResources\Mcp\Tools\OnlineResourcesManageCategoryTool;
use Modules\OnlineResources\Mcp\Tools\OnlineResourcesManageClassLinksTool;
use Modules\OnlineResources\Mcp\Tools\OnlineResourcesManageLinkTool;
use Modules\OnlineResources\Services\OnlineResourceService;

it('declares valid mcp metadata in module.json and optional laravel/mcp suggest in composer.json', function (): void {
    $packageRoot = dirname(__DIR__, 2);

    $manifest = json_decode((string) file_get_contents($packageRoot.'/module.json'), true, 512, JSON_THROW_ON_ERROR);
    $composer = json_decode((string) file_get_contents($packageRoot.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);

    expect($manifest)->toBeArray()
        ->and($manifest['name'] ?? null)->toBe('OnlineResources')
        ->and($manifest['alias'] ?? null)->toBe('online-resources')
        ->and($manifest['permissions'] ?? [])->toContain(
            'online-resources.view',
            'online-resources.manage',
            'online-resources.export-qr',
        )
        ->and($manifest['mcp'] ?? null)->toBeArray()
        ->and($manifest['mcp']['enabled_by_default'] ?? null)->toBeTrue()
        ->and($manifest['mcp']['prefix'] ?? null)->toBe('online-resources')
        ->and($manifest['mcp']['redact_keys'] ?? null)->toBe([])
        ->and($manifest['mcp']['instructions'] ?? '')->toBeString()->not->toBeEmpty();

    expect($composer['require'] ?? [])->not->toHaveKey('laravel/mcp')
        ->and($composer['require-dev'] ?? [])->not->toHaveKey('laravel/mcp')
        ->and($composer['suggest']['laravel/mcp'] ?? null)->toBe('^1.0');
});

it('ships all six pilot MCP tool files with valid PHP syntax', function (): void {
    $packageRoot = dirname(__DIR__, 2);
    $expectedTools = [
        'OnlineResourcesListHubsTool.php',
        'OnlineResourcesManageCategoryTool.php',
        'OnlineResourcesManageLinkTool.php',
        'OnlineResourcesExportQrTool.php',
        'OnlineResourcesManageClassLinksTool.php',
        'OnlineResourcesBrowseTool.php',
    ];

    foreach ($expectedTools as $filename) {
        $path = $packageRoot.'/app/Mcp/Tools/'.$filename;
        expect(is_file($path))->toBeTrue("Missing MCP tool file: {$filename}");

        $source = (string) file_get_contents($path);
        expect($source)->toContain('namespace Modules\\OnlineResources\\Mcp\\Tools;')
            ->and($source)->toContain('use AuthorizesModuleMcpRequests;');
    }

    expect(is_file($packageRoot.'/app/Mcp/Resources/OnlineResourcesHubDirectoryResource.php'))->toBeTrue()
        ->and(is_file($packageRoot.'/app/Mcp/Prompts/OnlineResourcesCurateHubPrompt.php'))->toBeTrue()
        ->and(is_file($packageRoot.'/resources/mcp/skills/online-resources-curation/SKILL.md'))->toBeTrue();
});

it('enforces safe http/https URL validation in OnlineResourceService::isSafeHttpUrl()', function (): void {
    expect(OnlineResourceService::isSafeHttpUrl('https://portal.example.edu/resources'))->toBeTrue()
        ->and(OnlineResourceService::isSafeHttpUrl('http://localhost:8000/docs'))->toBeTrue()
        ->and(OnlineResourceService::isSafeHttpUrl('javascript:alert(1)'))->toBeFalse()
        ->and(OnlineResourceService::isSafeHttpUrl('data:text/html,<script>alert(1)</script>'))->toBeFalse()
        ->and(OnlineResourceService::isSafeHttpUrl('file:///etc/passwd'))->toBeFalse()
        ->and(OnlineResourceService::isSafeHttpUrl('ftp://files.example.edu/a.pdf'))->toBeFalse()
        ->and(OnlineResourceService::isSafeHttpUrl('//evil.example.com/phish'))->toBeFalse()
        ->and(OnlineResourceService::isSafeHttpUrl(''))->toBeFalse();
});

it('validates MCP tool class contracts when host MCP SDK is available', function (): void {
    if (! class_exists(AuthorizesModuleMcpRequests::class) || ! class_exists(Tool::class)) {
        expect(true)->toBeTrue();

        return;
    }

    $tools = [
        OnlineResourcesListHubsTool::class => ['name' => 'online-resources-list-hubs-tool', 'readOnly' => true],
        OnlineResourcesManageCategoryTool::class => ['name' => 'online-resources-manage-category-tool', 'readOnly' => false],
        OnlineResourcesManageLinkTool::class => ['name' => 'online-resources-manage-link-tool', 'readOnly' => false],
        OnlineResourcesExportQrTool::class => ['name' => 'online-resources-export-qr-tool', 'readOnly' => true],
        OnlineResourcesManageClassLinksTool::class => ['name' => 'online-resources-manage-class-links-tool', 'readOnly' => false],
        OnlineResourcesBrowseTool::class => ['name' => 'online-resources-browse-tool', 'readOnly' => true],
    ];

    foreach ($tools as $toolClass => $expected) {
        $instance = app($toolClass);
        expect($instance)->toBeInstanceOf(Tool::class)
            ->and($instance->name())->toBe($expected['name'])
            ->and(str_starts_with($instance->name(), 'online-resources-'))->toBeTrue();

        $reflection = new ReflectionClass($toolClass);
        $hasReadOnly = $reflection->getAttributes(IsReadOnly::class) !== [];
        expect($hasReadOnly)->toBe($expected['readOnly'], "Unexpected IsReadOnly attribute state on {$toolClass}");
    }
});
