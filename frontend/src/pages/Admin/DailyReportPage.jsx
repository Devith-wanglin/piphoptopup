import { useState } from 'react';
import Field from '../../components/Field';
import DailyReport from './DailyReport';

const todayUtc = () => new Date().toISOString().slice(0, 10);

export default function DailyReportPage() {
  const [date, setDate] = useState(todayUtc);

  return (
    <>
      <h1 className="text-2xl font-bold">Daily report</h1>
      <div className="flex flex-wrap items-end gap-x-6 gap-y-2">
        <Field id="date" label="Date (UTC)" type="date" value={date} onChange={setDate} />
        <p className="max-w-md text-sm text-slate-600">
          Days are UTC days, not Cambodian days: in Cambodia, this day starts at 07:00 and ends at 07:00 the next
          morning.
        </p>
      </div>
      {date ? <DailyReport key={date} date={date} /> : <p className="text-slate-600">Choose a date.</p>}
    </>
  );
}
