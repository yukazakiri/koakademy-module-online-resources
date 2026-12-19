<?php

declare(strict_types=1);

namespace Modules\OnlineResources\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\School;
use App\Models\Scopes\SchoolScope;
use App\Models\Student;
use App\Models\User;
use App\Services\ApiIdentityService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\OnlineResources\Services\OnlineResourceQrService;
use Modules\OnlineResources\Services\OnlineResourceScopeRegistry;
use Modules\OnlineResources\Services\OnlineResourceService;

#[Name('online-resources-browse-tool')]
#[Description('Browse published school online resources and (for students or faculty) visible class online resources within the active school.')]
#[IsReadOnly]
final class OnlineResourcesBrowseTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->isModuleMcpAvailable()
            && $this->canRegisterForPersonas(
                admin: true,
                faculty: true,
                student: true,
            );
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireRead($request);
        $school = $this->school();

        $validated = $request->validate([
            'query' => ['nullable', 'string', 'max:120'],
            'include_classes' => ['nullable', 'boolean'],
        ]);

        $search = mb_trim((string) ($validated['query'] ?? ''));
        $includeClasses = array_key_exists('include_classes', $validated)
            ? (bool) $validated['include_classes']
            : true;

        $service = $this->resourceService();
        $qr = $this->qrService();

        $schoolCategories = [];
        $classGroups = [];

        if ($user->isStudentRole()) {
            $enrolledClasses = $includeClasses
                ? $this->enrolledClassesForStudent($user, $school)
                : new Collection;

            $portal = $service->forStudentPortal($school, $enrolledClasses, $user);
            $schoolCategories = $portal['school_categories'];
            $classGroups = $includeClasses ? $portal['class_groups'] : [];
            $persona = 'student';
        } elseif ($user->isFaculty()) {
            $schoolCategories = $service->serializedForOwner(
                owner: $school,
                onlyActive: true,
                includeAdminMeta: false,
                viewer: $user,
            );
            $persona = 'faculty';

            if ($includeClasses) {
                $faculty = $this->resolveFacultyForCaller($user, $school);
                if ($faculty !== null) {
                    $facultyClasses = Classes::query()
                        ->withoutGlobalScope(SchoolScope::class)
                        ->with(['school', 'Faculty', 'Subject', 'SubjectByCodeFallback', 'ShsSubject'])
                        ->where('school_id', $school->id)
                        ->where('faculty_id', (string) $faculty->id)
                        ->orderByDesc('id')
                        ->get();

                    $scopes = app(OnlineResourceScopeRegistry::class);

                    foreach ($facultyClasses as $class) {
                        $categories = $service->serializedForOwner(
                            owner: $class,
                            onlyActive: true,
                            includeAdminMeta: false,
                            viewer: $user,
                        );

                        if ($categories === []) {
                            continue;
                        }

                        $meta = $scopes->forModel($class)->resolveHeaderMeta($class);
                        $classGroups[] = [
                            'class_id' => (int) $class->id,
                            'title' => $meta['title'],
                            'subtitle' => $meta['subtitle'],
                            'hub_url' => $meta['hub_url'],
                            'categories' => $categories,
                        ];
                    }
                }
            }
        } else {
            $schoolCategories = $service->serializedForOwner(
                owner: $school,
                onlyActive: true,
                includeAdminMeta: false,
                viewer: $user,
            );
            $persona = 'admin';
        }

        if ($search !== '') {
            $schoolCategories = $this->filterCategories($schoolCategories, $search);
            $filteredGroups = [];
            foreach ($classGroups as $group) {
                $filteredCats = $this->filterCategories($group['categories'] ?? [], $search);
                if ($filteredCats !== []) {
                    $group['categories'] = $filteredCats;
                    $filteredGroups[] = $group;
                }
            }
            $classGroups = $filteredGroups;
        }

        return Response::structured([
            'school_id' => $school->id,
            'school_name' => $school->name,
            'school_code' => $school->code,
            'hub_url' => $qr->schoolHubUrl($school),
            'persona' => $persona,
            'school_categories_count' => count($schoolCategories),
            'school_categories' => $schoolCategories,
            'class_groups_count' => count($classGroups),
            'class_groups' => $classGroups,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->max(120)->description('Optional search text to filter visible categories and links.'),
            'include_classes' => $schema->boolean()->description('Include enrolled/assigned class resource groups (defaults to true).'),
        ];
    }

    /**
     * @return Collection<int, Classes>
     */
    private function enrolledClassesForStudent(User $user, School $school): Collection
    {
        $student = app(ApiIdentityService::class)->studentFor($user);

        if (! $student instanceof Student) {
            return new Collection;
        }

        $classIds = ClassEnrollment::query()
            ->where('student_id', $student->id)
            ->pluck('class_id');

        if ($classIds->isEmpty()) {
            return new Collection;
        }

        return Classes::query()
            ->withoutGlobalScope(SchoolScope::class)
            ->with(['school', 'Faculty', 'Subject', 'SubjectByCodeFallback', 'ShsSubject'])
            ->where('school_id', $school->id)
            ->whereIn('id', $classIds)
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @param  list<array<string, mixed>>  $categories
     * @return list<array<string, mixed>>
     */
    private function filterCategories(array $categories, string $search): array
    {
        $needle = mb_strtolower($search);
        $matched = [];

        foreach ($categories as $category) {
            $categoryMatches = str_contains(mb_strtolower((string) ($category['name'] ?? '')), $needle)
                || str_contains(mb_strtolower((string) ($category['description'] ?? '')), $needle);

            if ($categoryMatches) {
                $matched[] = $category;

                continue;
            }

            $links = is_array($category['links'] ?? null) ? $category['links'] : [];
            $matchingLinks = array_values(array_filter(
                $links,
                static fn (array $link): bool => str_contains(mb_strtolower((string) ($link['title'] ?? '')), $needle)
                    || str_contains(mb_strtolower((string) ($link['description'] ?? '')), $needle)
                    || str_contains(mb_strtolower((string) ($link['url'] ?? '')), $needle),
            ));

            if ($matchingLinks !== []) {
                $category['links'] = $matchingLinks;
                $category['links_count'] = count($matchingLinks);
                $matched[] = $category;
            }
        }

        return $matched;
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
