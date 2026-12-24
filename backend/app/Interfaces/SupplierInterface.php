<?php

declare(strict_types=1);

namespace App\Interfaces;

use App\Exceptions\ApiException;
use App\Exceptions\DeliveryPendingException;
use App\Exceptions\DeliveryReportedLaterException;
use App\Exceptions\SupplierException;
use App\Models\Order;
use App\Models\Package;

interface SupplierInterface
{
    /**
     * Checked before the customer pays. Throws when this package cannot be delivered right now.
     *
     * @throws SupplierException|ApiException
     */
    public function assertCanDeliver(Package $package): void;

    /**
     * Deliver an order. FulfillOrderJob calls this again after an exception, so a real driver must send the order with
     * SupplierClient::order(), or call SupplierClient::claim() before it. They make sure that it is never delivered twice.
     *
     * A driver saves the reference of the supplier in `fulfillment_ref` as soon as the supplier has accepted the order.
     * The next call then asks about that order instead of sending it again.
     *
     * @return array{success: bool, supplier_ref: string|null, cost_usd?: string|null}
     *
     * @throws DeliveryPendingException while the supplier is still delivering
     * @throws DeliveryReportedLaterException when the supplier reports the result by itself
     * @throws SupplierException
     */
    public function fulfill(Order $order): array;
}
