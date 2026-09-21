import { useParams } from 'react-router-dom';
import { DealsPage } from './DealsPage';
import { INBOX_PIPELINES, ProgramInboxPage } from './WwwLeadsPage';

/** Skrzynka programu dla CP/AI/Energetyka/BSE; tabela dla pozostałych pipeline’ów. */
export function DealRouteSwitcher() {
  const { slug = '' } = useParams();
  if (/^\d+$/.test(slug)) {
    return <DealsPage />;
  }
  if (INBOX_PIPELINES.includes(slug as (typeof INBOX_PIPELINES)[number])) {
    return <ProgramInboxPage />;
  }
  return <DealsPage />;
}
