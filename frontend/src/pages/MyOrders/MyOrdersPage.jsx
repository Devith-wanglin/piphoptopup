import { ArrowLeftIcon } from 'lucide-react';
import { useRef } from 'react';
import { Link } from 'react-router-dom';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { getCustomer } from '../../api/auth';
import useFetch from '../../hooks/useFetch';
import km from '../../locales/km';
import AmbientBackground from '../Checkout/AmbientBackground';
import ErrorAlert from '../Checkout/ErrorAlert';
import StorefrontHeader from '../Checkout/StorefrontHeader';
import AccountForm from './AccountForm';
import Loading from './Loading';
import OrderHistory from './OrderHistory';

/**
 * The orders of a customer with an account. The server knows who is logged in, so after every login and logout the page
 * asks it again.
 */
export default function MyOrdersPage() {
  const { data: customer, error, isLoading, reload } = useFetch(getCustomer);
  const contentRef = useRef(null);

  const handleSessionChange = () => {
    // The button with the focus disappears. Keyboards and screen readers continue at the start of the new content.
    contentRef.current.focus({ preventScroll: true });
    reload();
  };

  return (
    // `dark` turns on the colors of the storefront (index.css), as in CheckoutPage.jsx.
    <div className="dark relative isolate min-h-screen overflow-x-clip bg-background text-foreground">
      <meta name="theme-color" content="#08090d" />
      <AmbientBackground />
      <StorefrontHeader />
      <main className="mx-auto flex max-w-2xl flex-col gap-6 px-4 pb-10 pt-4 sm:pt-8">
        <Button asChild variant="outline" size="md" className="self-start text-sm">
          <Link to="/">
            <ArrowLeftIcon aria-hidden="true" />
            {km.myOrders.backToShop}
          </Link>
        </Button>
        <Card>
          <section
            ref={contentRef}
            tabIndex={-1}
            aria-label={km.myOrders.title}
            className="flex flex-col gap-4 p-4 focus:outline-none sm:p-6"
          >
            {isLoading && <Loading />}
            {customer && <OrderHistory customer={customer} onSessionEnd={handleSessionChange} />}
            {error?.code === 'UNAUTHENTICATED' && <AccountForm onSuccess={handleSessionChange} />}
            {error && error.code !== 'UNAUTHENTICATED' && <ErrorAlert error={error} onRetry={reload} />}
          </section>
        </Card>
      </main>
    </div>
  );
}
