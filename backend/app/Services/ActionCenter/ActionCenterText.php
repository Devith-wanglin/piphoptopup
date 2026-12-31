<?php

declare(strict_types=1);

namespace App\Services\ActionCenter;

use App\Enums\AlertType;
use App\Enums\RobuxRoute;
use App\Models\InventoryAlert;
use App\Models\Order;

/**
 * Khmer titles, descriptions and safe next steps of the issues in the Action Center. No secret and no raw supplier
 * error is ever put here.
 */
class ActionCenterText
{
    /**
     * @return array{title: string, description: string, next_step: string}
     */
    public static function alert(InventoryAlert $alert): array
    {
        $context = $alert->context ?? [];
        $supplier = self::supplier($alert->supplier?->code ?? $context['supplier'] ?? null);
        $product = $context['product_code'] ?? $alert->supplierProduct?->product_code ?? $alert->package?->name ?? '';
        $package = $alert->package?->name ?? '';
        $quantity = $context['quantity'] ?? null;
        $reason = (string) ($context['reason'] ?? '');
        $orderNumber = $context['order_number'] ?? $alert->order?->order_number ?? '';

        // Only the stock of a Robux route has the name of one.
        $route = RobuxRoute::tryFrom($product)?->label();
        $product = $route === null ? $product : "Robux តាម {$route}";

        if ($alert->type === AlertType::OutOfStock && $route !== null) {
            return [
                'title' => 'Robux អស់ពីស្តុក',
                'description' => 'ស្តុករួម '.$route.' នៅ '.$supplier.' អស់ហើយ។ អតិថិជនទិញតាមផ្លូវនេះមិនបានទេ រហូតដល់មានស្តុកវិញ។',
                'next_step' => 'មិនចាំបាច់កែអ្វីទេ។ ប្រព័ន្ធពិនិត្យរៀងរាល់ 1 នាទី ហើយបើកលក់វិញដោយស្វ័យប្រវត្តិ។ អតិថិជននៅតែអាចទិញតាមផ្លូវផ្សេងដែលបើកលក់ និងមានស្តុក។',
            ];
        }

        return match ($alert->type) {
            AlertType::LowStock => [
                'title' => 'ស្តុកជិតអស់',
                // LimbLox does not say how many Robux it has for gamepasses.
                'description' => 'ស្តុករួម '.$route.' ក្នុងទីផ្សាររបស់ LimbLox '.($quantity === null ? 'ជិតអស់ហើយ។' : 'នៅសល់តែ '.$quantity.' Robux ដែលតិចជាង ឬស្មើនឹងកម្រិតជិតអស់។'),
                'next_step' => 'សូមពិនិត្យស្តុកនៅទំព័រ ពិនិត្យស្តុក រួចបង្កើនសមតុល្យ ឬរង់ចាំឱ្យស្តុកកើនឡើងវិញ។ ការដោះស្រាយនៅទីនេះមិនប្ដូរការបញ្ជាទិញ ឬការបង់ប្រាក់ទេ។',
            ],
            AlertType::OutOfStock => [
                'title' => 'អស់ពីស្តុក',
                'description' => 'ទំនិញ '.($product !== '' ? $product : 'នេះ').($package !== '' ? ' សម្រាប់កញ្ចប់ '.$package : '').' អស់ពីស្តុក ឬលែងមានក្នុងបញ្ជីតម្លៃរបស់ '.$supplier.'។',
                'next_step' => 'សូមពិនិត្យស្តុក និងកញ្ចប់នៅទំព័រ ពិនិត្យស្តុក ឬ កញ្ចប់។ បើស្តុកអស់ពិត សូមកែកញ្ចប់ ឬរង់ចាំឱ្យស្តុកមកវិញ។ ការដោះស្រាយនៅទីនេះមិនប្ដូរការបញ្ជាទិញ ឬការបង់ប្រាក់ទេ។',
            ],
            AlertType::StockRestored => [
                'title' => 'ស្តុកមកវិញហើយ',
                'description' => 'ទំនិញ '.($product !== '' ? $product : 'នេះ').' មានលក់វិញហើយ។',
                'next_step' => 'សូមផ្ទៀងផ្ទាត់ថាកញ្ចប់អាចលក់បាន រួចទទួលស្គាល់ ឬដោះស្រាយការជូនដំណឹងនេះ។',
            ],
            AlertType::SupplierDegraded => [
                'title' => 'អ្នកផ្គត់ផ្គង់មានបញ្ហាខ្លះ',
                'description' => 'ការពិនិត្យស្តុករបស់ '.$supplier.' មានបញ្ហា៖ '.($reason !== '' ? self::reason($reason) : 'មិនអាចអានចម្លើយបាន').'។',
                'next_step' => 'សូមពិនិត្យសុខភាពអ្នកផ្គត់ផ្គង់ និង log របស់ server។ បើបញ្ហាបន្ត សូមពិនិត្យ key នៅទំព័រ អ្នកផ្គត់ផ្គង់។',
            ],
            AlertType::SupplierUnavailable => [
                'title' => 'អ្នកផ្គត់ផ្គង់ប្រើមិនបាន',
                'description' => 'ការពិនិត្យស្តុករបស់ '.$supplier.' បរាជ័យជាប់គ្នា ឬ key ត្រូវបានបដិសេធ។ ការពិនិត្យចុងក្រោយ៖ '.($reason !== '' ? self::reason($reason) : 'មិនដឹង').'។',
                'next_step' => 'សូមពិនិត្យ key និងការភ្ជាប់ទៅ '.$supplier.' នៅទំព័រ អ្នកផ្គត់ផ្គង់ រួចសាកល្បងម្ដងទៀត។',
            ],
            AlertType::SupplierRecovered => [
                'title' => 'អ្នកផ្គត់ផ្គង់ដំណើរការវិញហើយ',
                'description' => 'ការពិនិត្យស្តុករបស់ '.$supplier.' ដំណើរការល្អវិញហើយ។',
                'next_step' => 'សូមផ្ទៀងផ្ទាត់ស្តុក និងសុខភាពអ្នកផ្គត់ផ្គង់ រួចទទួលស្គាល់ ឬដោះស្រាយការជូនដំណឹងនេះ។',
            ],
            AlertType::SyncFailure => [
                'title' => 'ពិនិត្យស្តុកមិនជោគជ័យ',
                'description' => 'ការពិនិត្យស្តុករបស់ '.$supplier.' បរាជ័យ៖ '.($reason !== '' ? self::reason($reason) : 'មិនអាចអានចម្លើយបាន').'។',
                'next_step' => 'សូមសាកល្បងពិនិត្យម្ដងទៀតនៅទំព័រ ពិនិត្យស្តុក។ បើនៅតែបរាជ័យ សូមពិនិត្យ log និង key របស់អ្នកផ្គត់ផ្គង់។',
            ],
            AlertType::LowBalance => [
                'title' => 'សមតុល្យអ្នកផ្គត់ផ្គង់ជិតអស់',
                'description' => 'នៅ '.$supplier.' យើងនៅសល់តែ $'.($context['balance_usd'] ?? '0.00').' ដែលតិចជាងកម្រិត $'.($context['limit_usd'] ?? '0.00').'។ បើអស់ អតិថិជនទិញមិនបានទេ។',
                'next_step' => 'សូមបញ្ចូលលុយទៅ wallet របស់ '.$supplier.'។ ក្រោយបញ្ចូលរួច ការជូនដំណឹងនេះបិទដោយខ្លួនឯងក្នុងរយៈពេល 5 នាទី។ អ្នកអាចប្ដូរកម្រិតនៅទំព័រ អ្នកផ្គត់ផ្គង់។',
            ],
            AlertType::BalanceRestored => [
                'title' => 'សមតុល្យត្រូវបានបញ្ចូលឡើងវិញ',
                'description' => 'សមតុល្យនៅ '.$supplier.' គឺ $'.($context['balance_usd'] ?? '0.00').' ដែលគ្រប់គ្រាន់វិញហើយ។',
                'next_step' => 'មិនចាំបាច់ធ្វើអ្វីទេ។ អ្នកអាចដោះស្រាយការជូនដំណឹងនេះ។',
            ],
            AlertType::OrderStuck => [
                'title' => 'ការបញ្ជាទិញជាប់គាំង',
                'description' => 'ការបញ្ជាទិញ '.($orderNumber !== '' ? $orderNumber : '#'.$alert->order_id).' បានបង់ប្រាក់ហើយ តែនៅរង់ចាំអ្នកផ្គត់ផ្គង់យូរពេក។',
                'next_step' => 'សូមបើកការបញ្ជាទិញនេះ រួចពិនិត្យស្ថានភាពជាមួយអ្នកផ្គត់ផ្គង់មុននឹងធ្វើអ្វីបន្ត។ ការដោះស្រាយនៅទីនេះមិនប្ដូរការបញ្ជាទិញ ឬការបង់ប្រាក់ទេ។',
            ],
        };
    }

    /**
     * @return array{title: string, description: string, next_step: string}
     */
    public static function order(Order $order, string $type): array
    {
        $number = $order->order_number;
        $package = $order->package?->name ?? '';
        $player = $order->player_name ?? '';
        $supplier = self::supplier($order->fulfillment_supplier ?: $order->boundSupplier());

        return match ($type) {
            'order_payment_mismatch' => [
                'title' => 'បញ្ហាការបង់ប្រាក់',
                'description' => 'ការបង់ប្រាក់សម្រាប់ការបញ្ជាទិញ '.$number.' ('.$package.') មិនត្រូវនឹងចំនួនដែលត្រូវបង់។',
                'next_step' => 'សូមបើកការបញ្ជាទិញ ពិនិត្យការបង់ប្រាក់ជាមួយគណនី Bakong រួចដោះស្រាយនៅទំព័រការបញ្ជាទិញ។ ការដោះស្រាយនៅទីនេះមិនប្ដូរការបញ្ជាទិញ ឬការបង់ប្រាក់ទេ។',
            ],
            'order_manual_review' => [
                'title' => 'ការបញ្ជាទិញត្រូវការពិនិត្យដោយដៃ',
                'description' => 'ការបញ្ជាទិញ '.$number.' សម្រាប់ '.$package.' របស់ '.$player.' ត្រូវការការសម្រេចរបស់អ្នក៖ '.self::reason((string) ($order->failure_reason ?? '')).'។',
                'next_step' => 'សូមបើកការបញ្ជាទិញនេះ រួចកំណត់ថាជោគជ័យ ឬមិនជោគជ័យនៅទំព័រការបញ្ជាទិញ។ ការដោះស្រាយនៅទីនេះមិនប្ដូរការបញ្ជាទិញ ឬការបង់ប្រាក់ទេ។',
            ],
            default => [
                'title' => 'ការផ្ញើមិនទាន់បញ្ចប់',
                'description' => 'ការបញ្ជាទិញ '.$number.' សម្រាប់ '.$package.' បង់ប្រាក់ហើយ តែមិនទាន់បានបញ្ចប់ជាមួយ '.($supplier !== '' ? $supplier : 'អ្នកផ្គត់ផ្គង់').' ទេ។',
                'next_step' => 'សូមបើកការបញ្ជាទិញ រួចពិនិត្យស្ថានភាពជាមួយអ្នកផ្គត់ផ្គង់មុននឹងធ្វើអ្វីបន្ត។ ការដោះស្រាយនៅទីនេះមិនប្ដូរការបញ្ជាទិញ ឬការបង់ប្រាក់ទេ។',
            ],
        };
    }

    private static function supplier(?string $code): string
    {
        return match ($code) {
            'topix' => 'Topix',
            'limblox' => 'LimbLox',
            'gamecore' => 'GameCore',
            default => 'អ្នកផ្គត់ផ្គង់',
        };
    }

    private static function reason(string $reason): string
    {
        return match ($reason) {
            'late_payment' => 'អតិថិជនបានបង់ប្រាក់ក្រោយពេល KHQR ផុតកំណត់',
            'amount_mismatch' => 'ចំនួនប្រាក់ ឬរូបិយប័ណ្ណមិនត្រូវ',
            'supplier_failed' => 'អ្នកផ្គត់ផ្គង់ផ្ញើមិនបាន',
            'out_of_stock' => 'អស់ពីស្តុក',
            'unsupported_value' => 'SKU គ្មានតម្លៃកាត',
            'delivery_unclear' => 'មិនច្បាស់ថាបានផ្ញើហើយឬនៅ',
            'supplier_check_unavailable' => 'មិនអាចពិនិត្យស្តុកបាន',
            'rejected_key' => 'អ្នកផ្គត់ផ្គង់មិនទទួល key',
            'timeout' => 'អ្នកផ្គត់ផ្គង់មិនឆ្លើយទាន់ពេល',
            'rate_limited' => 'សួរញឹកញាប់ពេក',
            'server_error' => 'ប្រព័ន្ធអ្នកផ្គត់ផ្គង់មានបញ្ហា',
            'refused' => 'អ្នកផ្គត់ផ្គង់មិនទទួលសំណួរ',
            'unusable_answer' => 'ចម្លើយអានមិនបាន',
            'suspicious_list' => 'បញ្ជីតម្លៃបាត់ទំនិញច្រើនខុសធម្មតា',
            default => $reason !== '' ? $reason : 'មិនដឹងមូលហេតុ',
        };
    }
}
