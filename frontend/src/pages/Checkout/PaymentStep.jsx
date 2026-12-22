import Alert from '../../components/Alert';
import Button from '../../components/Button';
import Card from '../../components/Card';
import useOrderPolling from '../../hooks/useOrderPolling';
import { getErrorMessage } from '../../utils/errorMessages';
import OrderStatus from './OrderStatus';
import OrderSummary from './OrderSummary';
import SupportNote from './SupportNote';

export default function PaymentStep({ initialOrder, onNewOrder }) {
  const { order, error, isPolling, checkAgain } = useOrderPolling(initialOrder);
  const isMissing = error?.code === 'ORDER_NOT_FOUND';
  const canCheckAgain = !isPolling && !isMissing && order.status !== 'completed';

  return (
    <>
      {error && !isMissing && (
        <Alert tone="warning">
          {getErrorMessage(error)} {isPolling && 'We keep trying.'} If you already paid, do not pay again.
        </Alert>
      )}
      <Card>
        <OrderStatus order={order} isMissing={isMissing} isPolling={isPolling} onNewOrder={onNewOrder} />
        {canCheckAgain && (
          <Button variant="secondary" onClick={checkAgain}>
            Check again
          </Button>
        )}
      </Card>
      <Card>
        <OrderSummary order={order} />
        <SupportNote orderNumber={order.order_number} />
      </Card>
    </>
  );
}
