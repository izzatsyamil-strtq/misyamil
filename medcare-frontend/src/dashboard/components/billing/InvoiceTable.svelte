<script lang="ts">
  import StatusBadge from '../ui/StatusBadge.svelte';
  import StateBox from '../ui/StateBox.svelte';
  import type { InvoiceListItem } from '../../../api/types';
  import { remainingCents } from '../../../api/money';
  import { formatCents, formatMoney } from '../../format';
  import { humanize, invoiceStatusTone } from '../../labels';

  interface Props {
    rows: InvoiceListItem[];
  }

  let { rows }: Props = $props();
</script>

{#if rows.length === 0}
  <StateBox kind="empty" title="No invoices found" message="Try a different status." />
{:else}
  <div class="table-wrap">
    <table class="dash-table">
      <thead>
        <tr>
          <th scope="col">Invoice</th>
          <th scope="col">Patient</th>
          <th scope="col">MRN</th>
          <th scope="col">Issued</th>
          <th scope="col" class="num">Total due</th>
          <th scope="col" class="num">Paid</th>
          <th scope="col" class="num">Balance</th>
          <th scope="col">Status</th>
        </tr>
      </thead>
      <tbody>
        {#each rows as invoice (invoice.id)}
          <tr>
            <td>{invoice.invoice_no}</td>
            <td>{invoice.first_name} {invoice.last_name}</td>
            <td>{invoice.mrn}</td>
            <td>{invoice.issued_date}</td>
            <td class="num">{formatMoney(invoice.total_due)}</td>
            <td class="num">{formatMoney(invoice.amount_paid)}</td>
            <td class="num">
              {invoice.status === 'void' ? '—' : formatCents(remainingCents(invoice))}
            </td>
            <td>
              <StatusBadge label={humanize(invoice.status)} tone={invoiceStatusTone(invoice.status)} />
            </td>
          </tr>
        {/each}
      </tbody>
    </table>
  </div>
{/if}
