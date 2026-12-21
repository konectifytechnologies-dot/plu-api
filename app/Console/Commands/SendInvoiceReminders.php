<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Models\PaymentReminder;
use App\Services\SMSService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Str;


class SendInvoiceReminders extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:send-invoice-reminders';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send rent payment reminders';

    /**
     * Execute the console command.
     */
    public function handle(SMSService $smsService)
    {
         $today = now()->startOfDay();
         $reminders = [];
         Invoice::with(['reminders', 'user'])->where('status', 'pending')
                  ->chunkById(100, function ($invoices) use ($today, &$reminders, $smsService) {
                        foreach ($invoices as $invoice){
                            $daysUntilDue = $today->diffInDays($invoice->due_date, false);
                            $reminderType = match ((int) $daysUntilDue) {
                                            7 => '7_days',
                                            2 => '2_days',
                                            1 => '1_day',
                                            default => null,
                            };
                            if (!$reminderType) {
                                continue;
                            }
                            $alreadySent = $invoice->reminders()
                                        ->where('type', $reminderType)
                                        ->exists();
                            if ($alreadySent) {
                                continue;
                            }

                            $reminderData = $invoice->invoice_reminder_data ?? [];
                            $phoneNumber = $reminderData['number'] ?? $invoice->user?->number;
                            if (!$phoneNumber) {
                                $this->warn("Skipping invoice {$invoice->invoice_number}: tenant phone number is missing.");
                                continue;
                            }

                            $name = $reminderData['name'] ?? $invoice->user?->name ?? 'Tenant';
                            $dueDate = Carbon::parse($invoice->due_date)->format('d M Y');
                            $invoiceUrl = $reminderData['url'] ?? $invoice->invoice_url;
                            $message = "Hello {$name}, this is a reminder that your rent is due on {$dueDate}. "
                                . "Please pay using {$invoiceUrl}.";

                            try {
                                $smsService->sendSms((string) $phoneNumber, $message);
                            } catch (\Throwable $exception) {
                                $this->error("Failed to send reminder for invoice {$invoice->invoice_number}: {$exception->getMessage()}");
                                continue;
                            }

                            $reminders[] = [
                                'id'=>Str::ulid(),
                                'invoice_id'=>$invoice->id,
                                'type'=>$reminderType,
                                'sent_at'=>now(),
                                'created_at'=>now(),
                                'updated_at'=>now(),
                            ];
                        }
            });
            PaymentReminder::insert($reminders);
            $this->info('Invoice reminders processed.');
            return Command::SUCCESS;
    }
}
