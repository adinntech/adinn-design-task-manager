<?php

namespace App\Livewire\Operations;

use App\Services\Operations\IncomingSubmissionService;
use App\Services\Operations\ReworkQueueService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Operational Team -> Rework. The Submission Job filters without Status (Zoho Project Number,
 * Vertical, Designer, Media Type and the search box), kept in the URL. Reads go through
 * ReworkQueueService, limited to the user's verticals.
 */
class ReworkJobs extends Component
{
    use WithPagination;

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

    public const PER_PAGE_OPTIONS = [10, 25, 50];

    #[Url(as: 'per_page', except: 10)]
    public int $perPage = 10;

    public string $filterError = '';

    private const PROPERTY_TO_FILTER = [
        'zoho' => 'zoho', 'vertical' => 'vertical', 'mediaType' => 'media_type', 'designer' => 'designer', 'search' => 'search',
    ];

    public function mount(): void
    {
        abort_unless((bool) Auth::user()?->usesOperationsModule(), 403);
    }

    public function updated(string $property): void
    {
        if (array_key_exists($property, self::PROPERTY_TO_FILTER) || $property === 'perPage') {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(array_keys(self::PROPERTY_TO_FILTER));
        $this->filterError = '';
        $this->resetPage();
    }

    public function render(IncomingSubmissionService $submissions, ReworkQueueService $rework)
    {
        $user = Auth::user();
        $filters = $this->validFilters($submissions);
        $this->perPage = in_array($this->perPage, self::PER_PAGE_OPTIONS, true) ? $this->perPage : self::PER_PAGE_OPTIONS[0];

        $paginator = $rework->paginate($user, $filters, $this->perPage, $this->getPage());
        if ($paginator->isEmpty() && $paginator->currentPage() > 1 && $paginator->total() > 0) {
            $this->setPage($paginator->lastPage());
            $paginator = $rework->paginate($user, $filters, $this->perPage, $paginator->lastPage());
        }

        return view('livewire.operations.rework-jobs', [
            'rows' => collect($paginator->items())->map(fn ($cycle) => $rework->row($cycle)),
            'paginator' => $paginator,
            'options' => $submissions->filterOptions($user),
            'hasFilters' => collect(self::PROPERTY_TO_FILTER)->keys()->contains(fn ($p) => $this->{$p} !== ''),
            'openCount' => $rework->openCount($user),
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

            return $service->validateFilters(Auth::user(), $input);
        } catch (ValidationException $e) {
            $this->filterError = collect($e->errors())->flatten()->first() ?? 'One of the filters is not valid.';
            $map = array_flip(self::PROPERTY_TO_FILTER);
            foreach (array_keys($e->errors()) as $key) {
                if (isset($map[$key])) {
                    $this->{$map[$key]} = '';
                }
            }

            return $service->validateFilters(Auth::user(), array_intersect_key($input, array_flip(array_diff(array_keys($input), array_keys($e->errors())))));
        }
    }
}
