<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\CustomerOrder;
use App\Services\Sms\OrderSms;
use App\Services\Sms\SmsException;
use App\Support\BusinessContext;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Automatic debt reminder SMS for stationery customer orders (P3-1), run daily at 09:00 EAT.
 * For every active stationery business with the setting on and the Customers module: each
 * completed or delivered order still owing gets a reminder when OrderSms::autoDue says so
 * (deadline reached, then every 7 days, at most 3). Safe to run again the same day.
 */
class SendDebtRemindersCommand extends Command
{
    protected $signature = 'orders:send-debt-reminders {--date= : Act as if today were this date (testing)}';

    protected $description = 'Send the automatic debt reminder SMS for stationery customer orders';

    public function handle(OrderSms $sms): int
    {
        $today = Carbon::parse($this->option('date') ?? today()->toDateString())->startOfDay();
        $sent = 0;
        $businesses = Business::where('business_type', 'stationery')->where('is_active', true)->get()
            ->filter(fn (Business $b) => OrderSms::enabled($b, OrderSms::DEBT_SETTING) && in_array('customers', (array) $b->modules, true));

        foreach ($businesses as $business) {
            BusinessContext::run($business, function () use ($sms, $today, $business, &$sent) {
                $orders = CustomerOrder::with(['client', 'location', 'payments'])->whereIn('status', CustomerOrder::DEBT)->get();
                foreach ($orders as $order) {
                    if (! $sms->autoDue($order, $today)) {
                        continue;
                    }
                    try {
                        $sent += $sms->remind($order, true, null, $today)->sent;
                    } catch (SmsException $e) {
                        // SMS off or used up: nothing more for this business today.
                        $this->warn("{$business->name}: {$e->getMessage()}");

                        return;
                    } catch (\InvalidArgumentException) {
                        continue;
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });
        }
        $this->info("Debt reminders sent: {$sent}");

        return self::SUCCESS;
    }
}
