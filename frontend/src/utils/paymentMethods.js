/**
 * The look of each `payment_method` of the API. The marks are letters and not logos, because the logos belong to the banks.
 */
export const PAYMENT_BRANDS = {
  aba_khqr: { name: 'ABA Pay (KHQR)', mark: 'ABA', title: 'ABA PAY', className: 'bg-[#005D7E]' },
  bakong_khqr: { name: 'Bakong KHQR', mark: 'KHQR', title: 'KHQR', className: 'bg-[#E1232E]' },
};

/** An order says "bakong" or "anajakpay" for a Bakong KHQR, which is the gateway that made it. */
export const isAbaPay = (order) => order.payment.method === 'aba_khqr';
