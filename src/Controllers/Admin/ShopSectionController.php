<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Text;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Section;
use App\Models\ShopSection;
use App\Services\ShopSections;
use App\Services\WebRevalidator;

/**
 * The wholesale shop's departments and categories (admins and editors, owner request 2026-11-23): list, add, rename,
 * reorder and delete. A web address (slug) is made from the name when none is given and never changes afterwards. One
 * with styles cannot be deleted, nor the last one. Their pages are added and removed with them (ShopSections), and
 * every change refreshes the shop's menus, pages and redirects.
 */
abstract class ShopSectionController extends AdminController
{
    public function __construct(
        private readonly ShopSection $sections,
        protected readonly ShopSections $shop,
        private readonly Database $db,
        private readonly WebRevalidator $revalidator,
    ) {
    }

    /** "department" or "category", in messages. */
    abstract protected function label(): string;

    /** @return array<string, mixed> Rules of its own fields, besides the name, web address and order. */
    abstract protected function rules(): array;

    /**
     * Its own fields as they are saved (defaults filled in), checked against the shop as it is.
     *
     * @param array<string, mixed> $data the validated input, with the slug
     * @param array<string, mixed>|null $before as saved, when it is changed
     * @return array<string, mixed>
     */
    abstract protected function prepare(array $data, ?array $before): array;

    /**
     * What changes with it (its pages and redirects), inside the transaction that saves it.
     *
     * @param array<string, mixed> $section as saved now
     * @param array<string, mixed>|null $before as saved before, when it was changed
     * @param array<string, mixed> $data what prepare() returned
     */
    abstract protected function saved(array $section, ?array $before, array $data): void;

    /**
     * Why it cannot be deleted (besides having styles or being the last one), or null.
     *
     * @param array<string, mixed> $section
     */
    protected function deleteProblem(array $section): ?string
    {
        return null;
    }

    /**
     * What goes with it (its pages, which then redirect), inside the transaction that deletes it.
     *
     * @param array<string, mixed> $section
     */
    abstract protected function removed(array $section): void;

    /**
     * Adds what the admin shows besides the number of styles (`styles`).
     *
     * @param list<array<string, mixed>> $sections
     * @return list<array<string, mixed>>
     */
    protected function decorate(array $sections): array
    {
        return $sections;
    }

    /** GET: every one in staff order, with its number of styles (`styles`, whatever their status). */
    public function index(Request $request): Response
    {
        $this->authorize($request, 'editor');

        return Response::data($this->decorate($this->sections->withCounts()));
    }

    /** POST {name, slug?, sort_order?, …} */
    public function store(Request $request): Response
    {
        $this->authorize($request, 'editor');
        $data = $this->validated($request, null);

        $id = $this->db->transaction(function () use ($data): int {
            $id = $this->sections->create($data);
            $this->saved($this->findOrFail($id), null, $data);

            return $id;
        });
        $this->refreshWebsite();

        return Response::data($this->present($id), [], 201);
    }

    /** PUT {name, sort_order?, …}: the web address stays as it is. */
    public function update(Request $request): Response
    {
        $this->authorize($request, 'editor');
        $id = $this->id($request);
        $before = $this->findOrFail($id);
        $data = $this->validated($request, $before);

        $this->db->transaction(function () use ($id, $before, $data): void {
            $this->sections->updateById($id, $data);
            $this->saved($this->findOrFail($id), $before, $data);
        });
        $this->refreshWebsite();

        return Response::data($this->present($id));
    }

    public function destroy(Request $request): Response
    {
        $this->authorize($request, 'editor');
        $id = $this->id($request);
        $section = $this->findOrFail($id);
        $styles = $this->sections->styleCount($section['slug']);
        $problem = match (true) {
            $styles > 0 => sprintf(
                '%s has %d style%s in the shop (shown or not). Move %s to another %s first.',
                $section['name'],
                $styles,
                $styles === 1 ? '' : 's',
                $styles === 1 ? 'it' : 'them',
                $this->label(),
            ),
            $this->sections->count() <= 1 => "The shop needs at least one {$this->label()}.",
            default => $this->deleteProblem($section),
        };
        if ($problem !== null) {
            throw new HttpException(409, 'in_use', $problem);
        }

        $this->db->transaction(function () use ($id, $section): void {
            $this->removed($section);
            $this->sections->delete($id);
        });
        $this->refreshWebsite();

        return Response::noContent();
    }

    /** @return array<string, mixed> */
    protected function findOrFail(int $id): array
    {
        return $this->sections->find($id) ?? throw HttpException::notFound("This {$this->label()} does not exist.");
    }

    /**
     * @param array<string, mixed>|null $before
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?array $before): array
    {
        $slugMax = $this->sections::SLUG_MAX;
        $data = Validator::make($request->all(), [
            'name' => 'required|string|min:2|max:' . Section::NAME_MAX,
            'slug' => 'nullable|slug|max:' . $slugMax,
            'sort_order' => 'nullable|int|min:0|max:1000000',
        ] + $this->rules())->validate();
        $data['name'] = trim($data['name']);

        if ($this->sections->nameExists($data['name'], $before['id'] ?? null)) {
            throw new ValidationException(['name' => "Another {$this->label()} is called {$data['name']}."]);
        }
        if (($data['sort_order'] ?? null) === null) {
            unset($data['sort_order']);
        }
        if ($before !== null) {
            $data['slug'] = $before['slug'];

            return $this->prepare($data, $before);
        }

        $given = ($data['slug'] ?? null) ?: null;
        $slug = $given ?? Text::slug($data['name'], $slugMax);
        $field = $given === null ? 'name' : 'slug';
        if ($slug === '') {
            throw new ValidationException(['name' => 'The name needs some letters or digits for the web address.']);
        }
        if ($this->sections->slugExists($slug)) {
            throw new ValidationException([$field => "Another {$this->label()} has the web address “{$slug}”."]);
        }
        $data['slug'] = $slug;

        return $this->prepare($data, null);
    }

    /** @return array<string, mixed> */
    private function present(int $id): array
    {
        $section = $this->findOrFail($id);
        $section['styles'] = $this->sections->styleCount($section['slug']);

        return $this->decorate([$section])[0];
    }

    /** The shop's menus and pages (categories), the styles' pages (products: their specs follow the category) and redirects. */
    private function refreshWebsite(): void
    {
        $this->revalidator->revalidate(['categories', 'products', 'redirects']);
    }
}
