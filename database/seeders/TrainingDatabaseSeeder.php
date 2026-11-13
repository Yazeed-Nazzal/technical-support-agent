<?php

namespace Database\Seeders;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Fixed development fixtures only; this class implements no purchase or support workflow. */
class TrainingDatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    private const string DATE = '2026-11-01 09:00:00';

    /** Seed all fixtures atomically, refusing to install development credentials in production. */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('Training fixtures may only be seeded in local or testing environments.');
        }

        DB::transaction(function (): void {
            $this->seedUsers();
            $this->seedCourses();
            $this->seedOrders();
            $this->seedTickets();
        });
    }

    /** Create fixed identities without allowing role assignment through the public User fillable list. */
    private function seedUsers(): void
    {
        foreach (['Amina', 'Omar', 'Lina', 'Yusuf', 'Noor', 'Sara', 'Khaled', 'Dana'] as $index => $name) {
            $email = $index < 5 ? 'student'.($index + 1).'@example.test' : ($index < 7 ? 'support'.($index - 4).'@example.test' : 'admin@example.test');
            $user = User::firstOrNew(['email' => $email]);
            $user->forceFill([
                'name' => $name, 'role' => $index < 5 ? 'student' : ($index < 7 ? 'support_agent' : 'admin'),
                'password' => 'StudentSupport-Dev-Only-2026!', 'email_verified_at' => self::DATE,
                'created_at' => self::DATE, 'updated_at' => self::DATE,
            ])->save();
        }
    }

    /** Upsert the fixed catalog by its development fixture title. */
    private function seedCourses(): void
    {
        foreach ($this->catalog() as $index => $title) {
            Course::updateOrCreate(['title' => $title], [
                'description' => 'Practical lessons and exercises in '.$title.'.',
                'price' => ($index + 1).'0.00', 'is_active' => $index !== 9,
                'created_at' => self::DATE, 'updated_at' => self::DATE,
            ]);
        }
    }

    /**
     * List stable catalog titles; array positions are fixture references, not database IDs.
     *
     * @return list<string>
     */
    private function catalog(): array
    {
        return ['PHP Foundations', 'Laravel Essentials', 'Database Design', 'Vue Fundamentals', 'API Design', 'Software Testing', 'Git Collaboration', 'Web Security', 'Cloud Fundamentals', 'Advanced SQL'];
    }

    /**
     * Define payment attempt order and per-course enrollment outcomes independently of application logic.
     *
     * @return list<array{int, int, list<int>, list<string>, list<string|null>, string}>
     */
    private function scenarios(): array
    {
        return [
            [101, 1, [0], ['paid'], ['active'], 'completed'],
            [102, 1, [1], ['paid'], [null], 'confirmed'],
            [103, 1, [2], ['failed'], [null], 'pending'],
            [104, 1, [3], ['pending'], [null], 'pending'],
            [105, 1, [4], ['paid'], ['inactive'], 'completed'],
            [106, 1, [5], ['refunded'], ['active'], 'cancelled'],
            [107, 2, [0], ['paid'], ['active'], 'completed'],
            [108, 2, [1], ['failed', 'paid'], ['active'], 'completed'],
            [109, 2, [2], ['failed', 'failed', 'failed'], [null], 'pending'],
            [110, 3, [0, 1], ['paid'], ['active', null], 'confirmed'],
            [111, 3, [2, 3], ['paid'], ['active', 'active'], 'completed'],
            [112, 3, [4], ['pending'], [null], 'pending'],
            [113, 4, [5, 6], ['paid'], ['active', 'active'], 'completed'],
            [114, 4, [7], ['failed'], [null], 'cancelled'],
            [115, 4, [8], ['paid'], ['active'], 'completed'],
        ];
    }

    /** Resolve fixture references once, then persist each order and its explicitly listed children. */
    private function seedOrders(): void
    {
        $courses = Course::whereIn('title', $this->catalog())->get()->keyBy('title');
        $users = User::where('role', 'student')->get()->keyBy('email');
        foreach ($this->scenarios() as [$number, $student, $indices, $attempts, $enrollments, $status]) {
            $user = $users['student'.$student.'@example.test'];
            $selected = array_map(fn (int $index): Course => $courses[$this->catalog()[$index]], $indices);
            $total = array_sum(array_map(fn (int $index): int => ($index + 1) * 10, $indices));
            $order = Order::updateOrCreate(['order_number' => 'ORD-'.$number], [
                'user_id' => $user->id, 'status' => $status, 'total_amount' => $total,
                'created_at' => self::DATE, 'updated_at' => self::DATE,
            ]);
            $this->seedOrderCourses($order, $selected, $enrollments);
            $this->seedPayments($order, $attempts);
        }
    }

    /**
     * Store historical line prices and only the enrollments explicitly present in a scenario.
     *
     * @param  list<Course>  $courses
     * @param  list<string|null>  $enrollments
     */
    private function seedOrderCourses(Order $order, array $courses, array $enrollments): void
    {
        foreach ($courses as $index => $course) {
            OrderItem::updateOrCreate(['order_id' => $order->id, 'course_id' => $course->id], [
                'unit_price' => $course->price, 'created_at' => self::DATE, 'updated_at' => self::DATE,
            ]);
            if ($enrollments[$index] !== null) {
                Enrollment::updateOrCreate(['user_id' => $order->user_id, 'course_id' => $course->id], [
                    'status' => $enrollments[$index], 'enrolled_at' => '2026-11-01 09:10:00',
                    'created_at' => '2026-11-01 09:10:00', 'updated_at' => '2026-11-01 09:10:00',
                ]);
            }
        }
    }

    /**
     * Record fixed chronological attempts; failed and pending amounts are attempted, not captured, funds.
     *
     * @param  list<string>  $statuses
     */
    private function seedPayments(Order $order, array $statuses): void
    {
        foreach ($statuses as $index => $status) {
            $date = '2026-11-01 09:0'.($index + 1).':00';
            Payment::updateOrCreate(['transaction_reference' => 'DEV-'.$order->order_number.'-'.($index + 1)], [
                'order_id' => $order->id, 'amount' => $order->total_amount, 'status' => $status,
                'payment_method' => ['card', 'wallet', 'bank_transfer'][$index % 3],
                'paid_at' => in_array($status, ['paid', 'refunded'], true) ? $date : null,
                'created_at' => $date, 'updated_at' => $date,
            ]);
        }
    }

    /** Create varied tickets using only the explicitly seeded order and employee identities. */
    private function seedTickets(): void
    {
        $orders = Order::whereIn('order_number', array_map(fn (int $number): string => 'ORD-'.$number, range(101, 110)))->orderBy('order_number')->get();
        $employees = User::whereIn('email', ['support1@example.test', 'support2@example.test'])->orderBy('email')->get();
        foreach ($orders as $index => $order) {
            $assignedTo = in_array($index, [0, 9], true) ? null : $employees[$index % 2]->id;
            SupportTicket::updateOrCreate(['ticket_number' => 'TKT-'.(101 + $index)], $this->ticketAttributes($order, $index, $assignedTo));
        }
    }

    /**
     * Describe one ticket fixture without triggering a support workflow.
     *
     * @return array<string, mixed>
     */
    private function ticketAttributes(Order $order, int $index, ?int $assignedTo): array
    {
        $status = ['open', 'in_progress', 'resolved', 'closed'][$index % 4];
        $isResolved = in_array($status, ['resolved', 'closed'], true);

        return [
            'user_id' => $order->user_id, 'order_id' => $index === 9 ? null : $order->id,
            'assigned_to' => $assignedTo,
            'category' => ['payment_issue', 'enrollment_issue', 'order_issue', 'other'][$index % 4],
            'priority' => ['low', 'medium', 'high', 'critical'][$index % 4], 'status' => $status,
            'subject' => $index === 9 ? 'General learning platform question' : 'Review '.$order->order_number,
            'description' => 'Development support fixture for manual investigation; no automated actions have run.',
            'source' => ['customer', 'ai_agent', 'support_staff'][$index % 3],
            'resolution_notes' => $isResolved ? 'Development fixture marked reviewed; underlying diagnostic data is unchanged.' : null,
            'resolved_at' => $isResolved ? '2026-11-03 12:00:00' : null,
            'created_at' => '2026-11-02 10:00:00', 'updated_at' => '2026-11-03 12:00:00',
        ];
    }
}
