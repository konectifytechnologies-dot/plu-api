<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Tenancy;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class GenerateInvoices extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:generate-invoices';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate monthly rent invoices';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $invoiceCount = 0;
        Tenancy::with([
            'user' => fn ($query) => $query->where('is_deleted', false),
            'property.costs',
            'unit:id,name,rent',
        ])->where('status', 'active')->chunkById(100, function ($tenancies) use (&$invoiceCount) {
            DB::transaction(function () use ($tenancies, &$invoiceCount) {
                $invoices = [];
                $items = [];
                $invoiceNumbersInBatch = [];

                foreach ($tenancies as $tenancy) {
                    if (!$tenancy->user || !$tenancy->property || !$tenancy->unit) {
                        $this->warn("Skipping tenancy {$tenancy->id}: user, property, or unit is missing.");
                        continue;
                    }

                    $invoiceId = (string) Str::ulid();
                    $today = Carbon::today();
                    $dueDate = Carbon::create($today->year, $today->month, $tenancy->property->rent_due_date);
                    if ($today->greaterThan($dueDate)) {
                        $dueDate->addMonth();
                    }

                    $invoiceNumber = $this->makeInvoiceNumber($tenancy->property->name, $invoiceNumbersInBatch);
                    $invoiceNumbersInBatch[] = $invoiceNumber;
                    $invoiceUrl = 'https://app.pludevelopers.co.ke/invoice/' . $invoiceNumber;
                    $now = now();

                    $invoices[] = [
                        'id' => $invoiceId,
                        'property_id' => $tenancy->property->id,
                        'unit_id' => $tenancy->unit->id,
                        'invoice_number' => $invoiceNumber,
                        'status' => 'pending',
                        'invoice_url' => $invoiceUrl,
                        'due_date' => $dueDate->toDateString(),
                        'invoice_reminder_data' => json_encode([
                            'name' => $tenancy->user->name,
                            'email' => $tenancy->user->email,
                            'number' => $tenancy->user->number,
                            'due_date' => $tenancy->property->rent_due_date,
                            'message' => 'Your rent for ' . $dueDate->format('F Y') . ' will be due on ' . $dueDate->format('d F Y') . '. To pay, use the link below.',
                            'url' => $invoiceUrl,
                            'invoice_number' => $invoiceNumber,
                            'property_name' => $tenancy->property->name,
                        ]),
                        'created_at' => $now,
                        'updated_at' => $now,
                        'user_id'=>$tenancy->user_id
                    ];

                    $items[] = $this->makeInvoiceItem($invoiceId, 'Rent', 'Rent For ' . $dueDate->format('F Y'), (int) $tenancy->unit->rent, $now);
                    foreach ($tenancy->property->costs as $cost) {
                        $items[] = $this->makeInvoiceItem($invoiceId, $cost->title, $cost->title, (int) $cost->cost, $now);
                    }
                }

                if ($invoices) {
                    Invoice::insert($invoices);
                    InvoiceItem::insert($items);
                    $invoiceCount += count($invoices);
                }
            });
        });

        $this->info("Generated {$invoiceCount} monthly invoices.");
        return Command::SUCCESS;
    }

    /** @param array<int, string> $invoiceNumbersInBatch */
    private function makeInvoiceNumber(string $propertyName, array $invoiceNumbersInBatch): string
    {
        $words = preg_split('/\s+/', trim($propertyName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = collect($words)->map(fn ($word) => strtoupper(Str::substr($word, 0, 1)))->implode('');
        $initials = $initials !== '' ? $initials : 'INV';

        do {
            $invoiceNumber = $initials . '-INV' . strtoupper(Str::random(5));
        } while (in_array($invoiceNumber, $invoiceNumbersInBatch, true)
            || Invoice::where('invoice_number', $invoiceNumber)->exists());

        return $invoiceNumber;
    }

    private function makeInvoiceItem(string $invoiceId, string $name, string $description, int $amount, mixed $now): array
    {
        return [
            'id' => (string) Str::ulid(),
            'invoice_id' => $invoiceId,
            'item_name' => $name,
            'description' => $description,
            'amount' => $amount,
            'quantity' => 1,
            'total' => $amount,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
}
