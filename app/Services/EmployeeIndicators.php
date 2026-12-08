<?php

namespace App\Services;

use App\Models\CrmActivity;
use App\Models\CrmQuote;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EmployeeIndicators
{
    public function forUser(User $user, int $days = 30): array
    {
        $end = CarbonImmutable::now('America/Caracas');
        $start = $end->subDays($days - 1)->startOfDay();
        $range = [$start->setTimezone(config('app.timezone')), $end->setTimezone(config('app.timezone'))];

        $logins = Schema::hasTable('employee_login_events')
            ? DB::table('employee_login_events')->where('user_id', $user->id) : null;
        $tasks = Schema::hasTable('tasks')
            ? Task::where('user_id', $user->id)->select('status')->selectRaw('COUNT(*) as metric_count')->groupBy('status')->pluck('metric_count', 'status')->all() : null;
        $activities = Schema::hasTable('crm_activities')
            ? CrmActivity::where('created_by_user_id', $user->id)->whereBetween('occurred_at', $range)
                ->whereIn('type', ['call', 'email', 'whatsapp', 'meeting'])
                ->select('type')->selectRaw('COUNT(*) as metric_count')->groupBy('type')->pluck('metric_count', 'type')->all() : null;
        $quotes = Schema::hasTable('crm_quotes')
            ? CrmQuote::where('created_by_user_id', $user->id)->whereBetween('created_at', $range)
                ->select('status')->selectRaw('COUNT(*) as metric_count')->groupBy('status')->pluck('metric_count', 'status')->all() : null;
        $payments = Schema::hasTable('crm_quote_payment_orders') && Schema::hasTable('crm_quotes')
            ? DB::table('crm_quote_payment_orders as payments')->join('crm_quotes as quotes', 'quotes.id', '=', 'payments.crm_quote_id')
                ->where('quotes.created_by_user_id', $user->id)->whereNull('quotes.deleted_at')
                ->where('payments.status', 'paid')->whereBetween('payments.paid_at', $range)
                ->select('payments.currency')->selectRaw('SUM(payments.amount) as total')->groupBy('payments.currency')->get() : null;

        $completedInPeriod = Schema::hasTable('tasks') && Schema::hasColumn('tasks', 'completed_at') && Schema::hasColumn('tasks', 'completed_by_user_id')
            ? Task::where('completed_by_user_id', $user->id)->where('status', Task::STATUS_COMPLETED)
                ->whereBetween('completed_at', $range)->count() : null;
        $sentMessages = Schema::hasTable('communication_messages')
            && Schema::hasColumn('communication_messages', 'created_by')
            && Schema::hasColumn('communication_messages', 'sent_at')
            ? DB::table('communication_messages')->where('created_by', $user->id)
                ->where('direction', 'out')->where('status', 'sent')->whereBetween('sent_at', $range)->count() : null;

        return [
            'start' => $start, 'end' => $end,
            'logins' => $logins ? (clone $logins)->whereBetween('logged_in_at', $range)->count() : null,
            'last_login' => $logins ? (clone $logins)->max('logged_in_at') : null,
            'tasks_completed_in_period' => $completedInPeriod, 'messages_sent' => $sentMessages,
            'tasks' => $tasks, 'activities' => $activities, 'quotes' => $quotes, 'payments' => $payments,
            // Kanban has no explicit completion state. A final-looking column
            // name cannot reliably establish that a card was completed.
            'kanban_assigned' => Schema::hasTable('kanban_cards')
                ? DB::table('kanban_cards')->where('assigned_to_user_id', $user->id)->count() : null,
        ];
    }
}
