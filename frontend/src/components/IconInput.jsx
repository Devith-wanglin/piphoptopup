import { Input } from '@/components/ui/input';

/** Text field with an icon at its start. */
export default function IconInput({ icon: Icon, ...inputProps }) {
  return (
    <div className="relative">
      <Icon
        aria-hidden="true"
        className="pointer-events-none absolute left-3.5 top-1/2 size-5 -translate-y-1/2 text-muted-foreground"
      />
      <Input {...inputProps} className="pl-11 tabular-nums" />
    </div>
  );
}
