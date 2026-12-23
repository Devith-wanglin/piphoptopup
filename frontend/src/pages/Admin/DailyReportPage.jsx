import { useState } from 'react';
import Field from '../../components/Field';
import { getKhToday } from '../../utils/format';
import DailyReport from './DailyReport';

export default function DailyReportPage() {
  const [date, setDate] = useState(getKhToday);

  return (
    <>
      <h1 className="text-2xl font-bold">Daily report</h1>
      <div className="flex flex-wrap items-end gap-x-6 gap-y-2">
        <Field id="date" label="Date" type="date" value={date} onChange={setDate} />
        <p className="max-w-md text-sm text-slate-600">
          A day runs from midnight to midnight in Cambodia.
        </p>
      </div>
      {date ? <DailyReport key={date} date={date} /> : <p className="text-slate-600">Choose a date.</p>}
    </>
  );
}
