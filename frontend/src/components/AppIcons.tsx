import {
  AlertCircle,
  AlertTriangle,
  BarChart3,
  BellRing,
  BookOpen,
  Boxes,
  Calculator,
  CheckCircle2,
  ClipboardCheck,
  ClipboardList,
  CreditCard,
  FileCheck2,
  FilePlus2,
  FileSpreadsheet,
  HeartHandshake,
  Info,
  LayoutDashboard,
  Lock,
  Package,
  PackageCheck,
  PackageOpen,
  Receipt,
  RefreshCw,
  Scale,
  ShoppingBag,
  ShoppingCart,
  Store,
  Tags,
  Truck,
} from 'lucide-react';
import type { WorkspaceTab } from '../api/types.ts';
import type { NavGroupId } from '../routing/workflowRegistry.ts';

interface IconProps {
  size?: number;
  strokeWidth?: number;
  className?: string;
}

export function NavGroupIcon({
  groupId,
  size = 15,
  strokeWidth = 1.8,
  className,
}: IconProps & { groupId: NavGroupId }) {
  const props = { size, strokeWidth, className, 'aria-hidden': true as const };
  switch (groupId) {
    case 'catalogue':
      return <BookOpen {...props} />;
    case 'requests':
      return <ClipboardList {...props} />;
    case 'custody':
      return <Boxes {...props} />;
    case 'stage2_procurement':
      return <ShoppingBag {...props} />;
    case 'stage3_sales':
      return <Receipt {...props} />;
    case 'stage4_booths':
      return <Store {...props} />;
  }
}

export function WorkspaceIcon({
  tab,
  size = 15,
  strokeWidth = 1.75,
  className,
}: IconProps & { tab: WorkspaceTab }) {
  const props = { size, strokeWidth, className, 'aria-hidden': true as const };
  switch (tab) {
    case 'my_work':
      return <LayoutDashboard {...props} />;
    case 'catalogue':
      return <Tags {...props} />;
    case 'opening':
      return <ClipboardCheck {...props} />;
    case 'evidence':
      return <FileCheck2 {...props} />;
    case 'requisitions':
      return <FilePlus2 {...props} />;
    case 'reservations_holds':
      return <Lock {...props} />;
    case 'stock':
      return <Package {...props} />;
    case 'actual_issues':
      return <PackageCheck {...props} />;
    case 'replenishment_repf':
      return <RefreshCw {...props} />;
    case 'quotations_po':
      return <FileSpreadsheet {...props} />;
    case 'receiving_discrepancies':
      return <Truck {...props} />;
    case 'donations_restrictions':
      return <HeartHandshake {...props} />;
    case 'stage2_alerts_reports':
      return <BellRing {...props} />;
    case 'sales_buyers_orders':
      return <ShoppingCart {...props} />;
    case 'sales_finance_clocks':
      return <CreditCard {...props} />;
    case 'sales_customer_releases':
      return <PackageOpen {...props} />;
    case 'booth_setup_checkout':
      return <Store {...props} />;
    case 'booth_pos_manual':
      return <Calculator {...props} />;
    case 'booth_closeout_adj':
      return <Scale {...props} />;
    case 'stage4_alerts_reports':
      return <BarChart3 {...props} />;
  }
}

export type AlertTone = 'error' | 'warning' | 'success' | 'info';

export function AlertToneIcon({
  tone,
  size = 16,
  strokeWidth = 2,
  className,
}: IconProps & { tone: AlertTone }) {
  const props = { size, strokeWidth, className, 'aria-hidden': true as const };
  switch (tone) {
    case 'error':
      return <AlertCircle {...props} />;
    case 'warning':
      return <AlertTriangle {...props} />;
    case 'success':
      return <CheckCircle2 {...props} />;
    case 'info':
      return <Info {...props} />;
  }
}
