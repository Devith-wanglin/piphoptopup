import { useState } from 'react';
import Field from '../../components/Field';
import kmAdmin from '../../locales/kmAdmin';
import { getKhToday } from '../../utils/format';
import DailyReport from './DailyReport';

export default function DailyReportPage() {
  const [date, setDate] = useState(getKhToday);

  return (
    <>
      <h1 className="text-2xl font-bold">{kmAdmin.report.title}</h1>
      <div className="flex flex-wrap items-end gap-x-6 gap-y-2">
        <Field id="date" label={kmAdmin.report.date} type="date" value={date} onChange={setDate} />
        <p className="max-w-md text-sm text-slate-600">{kmAdmin.report.dayHint}</p>
      </div>
      {date ? <DailyReport key={date} date={date} /> : <p className="text-slate-600">{kmAdmin.report.chooseDate}</p>}
    </>
  );
}
