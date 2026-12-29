<?php

namespace App\Livewire\Operations;

use App\Services\Operations\IncomingSubmissionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Operational Team -> Submission Job (Incoming Jobs table). Filters live in the URL so a reload or the
 * browser's back button keeps them. All reads go through IncomingSubmissionService, which limits
 * rows to the signed-in user's verticals before any filter is applied.
 */
class IncomingSubmissions extends Component
{
    use WithPagination;

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $zoho = '';

    #[Url(except: '')]
    public string $vertical = '';

    #[Url(as: 'media_type', except: '')]
    public string $mediaType = '';

    #[Url(except: '')]
    public string $designer = '';

    #[Url(except: '')]
    public string $search = '';

    /** Card group (IncomingSubmissionService::GROUPS): In-house / Outsource Printing, Yet to Collect, Partially / Fully Collected. */
    #[Url(except: '')]
    public string $group = '';

    /** Rows per page (Submission Job footer). */
    public const PER_PAGE_OPTIONS = [10, 25, 50];

    #[Url(as: 'per_page', except: 10)]
    public int $perPage = 10;

    /** Message when a filter value was refused (e.g. another vertical typed into the URL). */
    public string $filterError = '';

    private const PROPERTY_TO_FILTER = [
        'status' => 'status', 'zoho' => 'zoho', 'vertical' => 'vertical', 'mediaType' => 'media_type',
        'designer' => 'designer', 'search' => 'search', 'group' => 'group',
    ];

    public function mount(): void
    {
        abort_unless((bool) Auth::user()?->usesOperationsModule(), 403);
    }

    public function updated(string $property): void
    {
        // A status and a card group never combine: picking a status leaves the group's list.
        if ($property === 'status' && $this->status !== '') {
            $this->group = '';
        }
        if (array_key_exists($property, self::PROPERTY_TO_FILTER) || $property === 'perPage') {
            $this->resetPage();
        }
    }

    /** A status card: the jobs of that status (and no card group). */
    public function showStatus(string $status): void
    {
        $this->status = $status;
        $this->group = '';
        $this->resetPage();
    }

    /** A printing / collection card: lists its jobs. */
    public function showGroup(string $group): void
    {
        $this->group = array_key_exists($group, IncomingSubmissionService::GROUPS) ? $group : '';
        $this->status = '';
        $this->resetPage();
    }

    /** The header search box (outside this component) sends its text here. */
    #[On('ops-search')]
    public function setSearch(string $term = ''): void
    {
        $this->search = mb_substr(trim($term), 0, 100);
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(array_keys(self::PROPERTY_TO_FILTER));
        $this->filterError = '';
        $this->resetPage();
        $this->dispatch('ops-filters-cleared');
    }

    public function render(IncomingSubmissionService $service)
    {
        $user = Auth::user();
        $filters = $this->validFilters($service);
        $this->perPage = in_array($this->perPage, self::PER_PAGE_OPTIONS, true) ? $this->perPage : self::PER_PAGE_OPTIONS[0];

        $paginator = $service->paginateWeb($user, $filters, $this->perPage, $this->getPage());

        // A page past the end (e.g. after another filter shrank the list) goes back to the last real page.
        if ($paginator->isEmpty() && $paginator->currentPage() > 1 && $paginator->total() > 0) {
            $this->setPage($paginator->lastPage());
            $paginator = $service->paginateWeb($user, $filters, $this->perPage, $paginator->lastPage());
        }

        return view('livewire.operations.incoming-submissions', [
            'rows' => collect($paginator->items())->map(fn ($task) => $service->summary($task)),
            'paginator' => $paginator,
            'options' => $service->filterOptions($user, true),
            'groups' => IncomingSubmissionService::GROUPS,
            'hasFilters' => collect(self::PROPERTY_TO_FILTER)->keys()->contains(fn ($p) => $this->{$p} !== ''),
            'incomingCount' => $service->incomingCount($user),
            'cards' => $service->statusCounts($user),
            'perPageOptions' => self::PER_PAGE_OPTIONS,
        ]);
    }

    /** Validated filters. A refused value is cleared and explained, never used to widen access. */
    private function validFilters(IncomingSubmissionService $service): array
    {
        $input = [];
        foreach (self::PROPERTY_TO_FILTER as $property => $key) {
            $input[$key] = $this->{$property};
        }

        try {
            $this->filterError = '';

            return $service->validateFilters(Auth::user(), $input, true);
        } catch (ValidationException $e) {
            $this->filterError = collect($e->errors())->flatten()->first() ?? 'One of the filters is not valid.';
            $map = array_flip(self::PROPERTY_TO_FILTER);
            foreach (array_keys($e->errors()) as $key) {
                if (isset($map[$key])) {
                    $this->{$map[$key]} = '';
                }
            }

            return $service->validateFilters(Auth::user(), array_intersect_key($input, array_flip(array_diff(array_keys($input), array_keys($e->errors())))), true);
        }
    }
}
