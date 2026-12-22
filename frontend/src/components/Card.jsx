export default function Card({ children }) {
  return (
    <section className="space-y-4 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 sm:p-6">
      {children}
    </section>
  );
}
