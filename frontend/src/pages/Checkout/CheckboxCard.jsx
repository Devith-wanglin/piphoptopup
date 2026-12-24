import { Checkbox } from '@/components/ui/checkbox';

/** The Enter key sends the form, like in a normal checkbox of the browser. The one of Radix ignores this key. */
const sendFormOnEnter = ({ key, currentTarget }) => {
  if (key === 'Enter') {
    currentTarget.form?.requestSubmit();
  }
};

/**
 * A checkbox and its text in one frame. A tap anywhere in the frame counts.
 */
export default function CheckboxCard({ children, ...checkboxProps }) {
  return (
    <label className="flex min-h-12 cursor-pointer items-start gap-3 rounded-xl border border-white/10 bg-white/[0.04] p-3 text-sm text-foreground">
      {/* The space below is for the error text, when the focus scrolls to this field. */}
      <Checkbox className="scroll-mb-40" onKeyDown={sendFormOnEnter} {...checkboxProps} />
      <span>{children}</span>
    </label>
  );
}
