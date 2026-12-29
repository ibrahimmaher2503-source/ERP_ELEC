<?php

namespace App\Modules\WorkshopRepairs\Presentation;

use App\Modules\Parties\Application\Contracts\CustomersApi;
use App\Modules\Parties\Application\Contracts\SearchCustomersRequest;
use App\Modules\Products\Application\Contracts\GetProductRequest;
use App\Modules\Products\Application\Contracts\ListMastersRequest;
use App\Modules\Products\Application\Contracts\ProductsApi;
use App\Modules\WorkshopRepairs\Application\TemporaryOutActions;
use App\Modules\WorkshopRepairs\Application\TemporaryOutQuery;
use App\Modules\WorkshopRepairs\Application\WorkshopAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class TemporaryOutsPage extends Component
{
    use WithPagination;

    public string $search = '';

    public string $kindFilter = '';

    public string $statusFilter = '';

    public bool $overdueOnly = false;

    public string $customerSearch = '';

    public string $productSearch = '';

    public bool $createOpen = false;

    public array $form = [
        'branch_id' => '',
        'kind' => 'replacement',
        'customer_id' => '',
        'job_id' => '',
        'original_ampere' => '',
        'ampere_mismatch_acknowledged' => false,
        'product_id' => '',
        'breaking_capacity' => '',
        'quantity' => '1',
        'serial_number' => '',
        'issued_on' => '',
        'expected_return_on' => '',
        'rental_rate_mode' => 'daily',
        'rental_unit_rate' => '',
        'rental_duration_value' => '',
        'deposit_amount' => '',
        'deposit_refundable' => true,
        'notes' => '',
    ];

    public bool $returnOpen = false;

    public ?int $returnId = null;

    public int $returnVersion = 0;

    public string $returnNumber = '';

    public array $returnForm = [
        'returned_on' => '',
        'return_condition' => 'good',
        'deposit_returned' => false,
        'notes' => '',
    ];

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedKindFilter(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedOverdueOnly(): void
    {
        $this->resetPage();
    }

    public function mount(): void
    {
        $actor = auth()->id();
        $branches = app(WorkshopAccess::class)->branches($actor);
        abort_unless($branches !== [], 403);
        $today = now('Africa/Cairo')->toDateString();
        $this->form['branch_id'] = (string) $branches[0]['id'];
        $this->form['issued_on'] = $today;
        $this->form['expected_return_on'] = now('Africa/Cairo')->addDays(7)->toDateString();
        $this->returnForm['returned_on'] = $today;

        if (in_array(request()->query('kind'), ['replacement', 'rental'], true)) {
            $this->form['kind'] = (string) request()->query('kind');
            $this->createOpen = true;
        }
        if (request()->filled('job') && ctype_digit((string) request()->query('job'))) {
            $job = DB::table('workshop_jobs')->find((int) request()->query('job'));
            if ($job && collect($branches)->contains('id', (int) $job->branch_id)) {
                $this->form['branch_id'] = (string) $job->branch_id;
                $this->form['job_id'] = (string) $job->id;
                $this->form['customer_id'] = (string) ($job->customer_id ?? '');
                $this->form['kind'] = 'replacement';
                $this->createOpen = true;
            }
        }
    }

    public function updatedFormProductId($value): void
    {
        if (empty($value)) {
            $this->form['breaking_capacity'] = '';

            return;
        }
        try {
            $product = app(ProductsApi::class)->getProduct(new GetProductRequest(auth()->id(), (int) $value))->product;
            $allowed = array_values(array_filter((array) ($product['breaking_capacities'] ?? [])));
            $this->form['breaking_capacity'] = count($allowed) === 1 ? $allowed[0] : '';
        } catch (\Throwable) {
            $this->form['breaking_capacity'] = '';
        }
    }

    public function updatedFormJobId($value): void
    {
        if (empty($value)) {
            return;
        }
        $job = DB::table('workshop_jobs')->find((int) $value);
        if ($job && $job->customer_id) {
            $this->form['customer_id'] = (string) $job->customer_id;
            $this->form['branch_id'] = (string) $job->branch_id;
        }
    }

    public function save(): void
    {
        app(TemporaryOutActions::class)->create(auth()->id(), $this->form);
        $this->createOpen = false;
        $today = now('Africa/Cairo')->toDateString();
        $this->form['job_id'] = '';
        $this->form['product_id'] = '';
        $this->form['breaking_capacity'] = '';
        $this->form['serial_number'] = '';
        $this->form['original_ampere'] = '';
        $this->form['ampere_mismatch_acknowledged'] = false;
        $this->form['notes'] = '';
        $this->form['issued_on'] = $today;
        $this->form['expected_return_on'] = now('Africa/Cairo')->addDays(7)->toDateString();
        session()->flash('status', 'تم تسجيل حركة الخروج المؤقت بنجاح (عهدة خارج المبيعات والمديونية).');
    }

    public function openReturn(int $id): void
    {
        $row = DB::table('workshop_temporary_outs')->find($id);
        abort_unless($row, 404);
        app(WorkshopAccess::class)->authorize(auth()->id(), (int) $row->branch_id, 'custody');
        $this->returnId = $id;
        $this->returnVersion = (int) $row->version;
        $this->returnNumber = $row->number;
        $this->returnForm = [
            'returned_on' => now('Africa/Cairo')->toDateString(),
            'return_condition' => 'good',
            'deposit_returned' => (bool) ($row->deposit_amount && $row->deposit_refundable),
            'notes' => '',
        ];
        $this->returnOpen = true;
    }

    public function saveReturn(): void
    {
        abort_unless($this->returnId !== null, 422);
        app(TemporaryOutActions::class)->markReturned(auth()->id(), $this->returnId, $this->returnVersion, $this->returnForm);
        $this->returnOpen = false;
        $this->returnId = null;
        session()->flash('status', 'تم تسجيل إرجاع المعدة وإغلاق العهدة بنجاح.');
    }

    public function convertToSale(int $id, int $version)
    {
        $orderId = app(TemporaryOutActions::class)->convertReplacementToSale(auth()->id(), $id, $version, (string) Str::uuid());
        session()->flash('status', 'تم تحويل البديل إلى مسودة أمر بيع وخصمه من العهدة.');

        return $this->redirectRoute('sales-orders.show', ['order' => $orderId], navigate: true);
    }

    public function exception($e, $stopPropagation): void
    {
        if ($e instanceof HttpException && in_array($e->getStatusCode(), [409, 422], true)) {
            $this->addError('operation', $e->getMessage() ?: 'تعذر تنفيذ العملية.');
            $stopPropagation();
        }
    }

    public function render()
    {
        $actor = auth()->id();
        $access = app(WorkshopAccess::class);
        $query = app(TemporaryOutQuery::class);

        $rows = $query->list($actor, [
            'search' => $this->search,
            'kind' => $this->kindFilter,
            'status' => $this->statusFilter,
            'overdue_only' => $this->overdueOnly,
        ])->paginate(20);
        $rows->getCollection()->transform(fn ($row) => $query->enrich($row));

        $branches = $access->branches($actor);
        $customers = [];
        try {
            $customers = app(CustomersApi::class)->searchCustomers(new SearchCustomersRequest($actor, mb_substr($this->customerSearch, 0, 120), 50));
        } catch (\Throwable) {
        }
        $products = [];
        try {
            $products = array_values(array_filter(
                app(ProductsApi::class)->listMasters(new ListMastersRequest($actor, 'products', mb_substr($this->productSearch, 0, 120), true, 1, 50))->items,
                fn ($p) => ($p['kind'] ?? '') !== 'service'
            ));
            if (! empty($this->form['product_id']) && ! collect($products)->contains('id', (int) $this->form['product_id'])) {
                $products[] = app(ProductsApi::class)->getProduct(new GetProductRequest($actor, (int) $this->form['product_id']))->product;
            }
        } catch (\Throwable) {
        }

        $selectedProduct = ! empty($this->form['product_id']) ? collect($products)->firstWhere('id', (int) $this->form['product_id']) : null;
        $selectedKaOptions = array_values(array_filter((array) ($selectedProduct['breaking_capacities'] ?? [])));
        $selectedReplacementAmpere = $selectedProduct ? (app(ProductsApi::class)->extractGuidedSpec($selectedProduct)['spec_ampere'] ?? '') : '';
        $jobs = DB::table('workshop_jobs')->whereIn('branch_id', array_column($branches, 'id'))->whereNotIn('status', ['delivered', 'returned_unrepaired'])->orderByDesc('id')->limit(50)->get(['id', 'number', 'customer_name', 'branch_id']);

        return view('workshops.temporary-outs', [
            'rows' => $rows,
            'summary' => $query->summary($actor),
            'branches' => $branches,
            'customers' => $customers,
            'products' => $products,
            'selectedProduct' => $selectedProduct,
            'selectedKaOptions' => $selectedKaOptions,
            'selectedReplacementAmpere' => $selectedReplacementAmpere,
            'jobs' => $jobs,
            'canCustody' => $access->branches($actor, 'custody') !== [],
        ])->layout('layouts::app', ['title' => 'الخروج المؤقت (بديل / إيجار)']);
    }
}
