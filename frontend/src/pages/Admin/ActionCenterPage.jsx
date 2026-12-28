import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { listActionCenterIssues } from '../../api/admin/actionCenter';
import Alert from '../../components/Alert';
import PagedResults from '../../components/PagedResults';
import UrlFilters from '../../components/UrlFilters';
import kmAdmin from '../../locales/kmAdmin';
import {
  ISSUE_ITEM_TYPES,
  ISSUE_SEVERITIES,
  ISSUE_STATUSES,
  getItemType,
  getIssueSeverity,
  getIssueStatus,
} from '../../utils/actionCenter';
import ActionCenterModal from './ActionCenterModal';
import ActionCenterSummary from './ActionCenterSummary';
import ActionCenterTable from './ActionCenterTable';

const FILTERS = [
  { name: 'severity', label: kmAdmin.actionCenter.severity, options: ISSUE_SEVERITIES.map((severity) => [severity, getIssueSeverity(severity).label]) },
  { name: 'item_type', label: kmAdmin.actionCenter.itemType, options: ISSUE_ITEM_TYPES.map((type) => [type, getItemType(type)]) },
  { name: 'status', label: kmAdmin.common.status, options: ISSUE_STATUSES.map((status) => [status, getIssueStatus(status).label]) },
];

export default function ActionCenterPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const query = searchParams.toString();
  const [version, setVersion] = useState(1);
  const [message, setMessage] = useState(null);
  const [openId, setOpenId] = useState(null);

  const handleChanged = (text) => {
    setMessage(text);
    setVersion((previous) => previous + 1);
  };

  return (
    <>
      <h1 className="text-2xl font-bold">{kmAdmin.nav.actionCenter}</h1>
      <p className="max-w-3xl text-sm text-muted-foreground">{kmAdmin.actionCenter.hint}</p>
      <ActionCenterSummary key={`${query}|${version}`} />
      {message && <Alert tone="success">{message}</Alert>}
      <UrlFilters id="action-center" searchLabel={kmAdmin.actionCenter.search} filters={FILTERS} query={query} onApply={setSearchParams} />
      <PagedResults
        key={`${query}|${version}`}
        query={query}
        fetchPage={listActionCenterIssues}
        emptyText={kmAdmin.actionCenter.none}
        onPageChange={(page) => setSearchParams({ ...Object.fromEntries(searchParams), page })}
      >
        {(issues) => <ActionCenterTable issues={issues} onOpen={setOpenId} />}
      </PagedResults>
      {openId !== null && <ActionCenterModal issueId={openId} onChanged={handleChanged} onClose={() => setOpenId(null)} />}
    </>
  );
}
