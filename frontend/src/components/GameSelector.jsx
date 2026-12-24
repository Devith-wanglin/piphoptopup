import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import km from '../locales/km';

export default function GameSelector({ games, value, onChange }) {
  return (
    <ToggleGroup
      type="single"
      variant="outline"
      size="lg"
      aria-label={km.fields.game}
      value={value}
      // A click on the selected game sends an empty value. One game always stays selected.
      onValueChange={(slug) => slug && onChange(slug)}
      className="grid grid-cols-2 items-stretch gap-3"
    >
      {games.map(({ slug, name }) => (
        <ToggleGroupItem key={slug} value={slug} className="h-auto min-h-12 whitespace-normal py-2 last:odd:col-span-2">
          {name}
        </ToggleGroupItem>
      ))}
    </ToggleGroup>
  );
}
