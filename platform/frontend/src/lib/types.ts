export type Money = string;

export interface Member {
  id: string; memberCode: string; fullName: string; phone: string; email: string | null; address: string | null;
  status: "ACTIVE" | "INACTIVE"; registeredAt: string;
  currentSubscription?: { id: string; status: string; endDate: string | null; plan: { name: string } } | null;
  outstandingBalance?: Money;
}

export interface BalanceInvoice { id: string; invoiceNumber: string; type: string; subscriptionId: string | null; issueDate: string; dueDate: string; total: Money; paid: Money; outstanding: Money }
export interface Balance {
  outstanding: Money; overdue: Money; credit: Money; netBalance: Money; hasDebt: boolean; renewalBlocked: boolean;
  openInvoices: BalanceInvoice[]; blockingInvoices: BalanceInvoice[]; renewalBlockedReason?: string | null;
}

export interface MemberProfile extends Member {
  balance: Balance; totalPaid: Money; notesCount: number; subscriptionsCount: number;
  currentSubscription: { id: string; subscriptionNo: string; status: string; plan: { id: string; name: string }; startDate: string | null; endDate: string | null; daysRemaining: number | null } | null;
}

export interface Plan {
  id: string; name: string; description: string | null; price: Money; durationUnit: "DAY" | "WEEK" | "MONTH" | "YEAR"; durationValue: number;
  features: string[]; visitLimit: number | null; hourLimit: number | null; maxFreezeDays: number; maxFreezeCount: number; gracePeriodDays: number;
  status: "ACTIVE" | "INACTIVE" | "ARCHIVED"; activeSubscriptions?: number;
}

export interface Subscription {
  id: string; subscriptionNo: string; memberId: string; planId: string; status: string; plannedStartDate: string; startDate: string | null; endDate: string | null;
  price: Money; discount: Money; autoRenew: boolean; frozenDaysUsed: number; freezeCount: number; maxFreezeDays: number; maxFreezeCount: number; gracePeriodDays: number;
  totalBilled: Money; amountPaid: Money; outstandingBalance: Money; statusReason: string | null;
  member?: { id: string; fullName: string; memberCode: string; phone: string; email?: string | null; status?: string };
  plan?: { id: string; name: string } & Partial<Plan>;
}

export interface Freeze { id: string; startDate: string; endDate: string; actualEndDate: string | null; creditedDays: number; status: string; reason: string; overrideReason: string | null; createdAt: string }

export interface SubscriptionDetail extends Subscription {
  freezes: Freeze[];
  freezeAllowance: { maxDays: number; usedDays: number; reservedDays: number; remainingDays: number; maxCount: number; usedCount: number };
  daysRemaining: number;
}

export interface Invoice {
  id: string; invoiceNumber: string; memberId: string; subscriptionId: string | null; type: string; status: string; issueDate: string; dueDate: string;
  subtotal: Money; discount: Money; total: Money; amountPaid: Money; notes: string | null; voidReason: string | null;
  member?: { id: string; fullName: string; memberCode: string }; subscription?: { id: string; subscriptionNo: string } | null;
  items?: { id: string; description: string; quantity: number; unitPrice: Money; discount: Money; lineTotal: Money }[];
}

export interface PaymentMethod { id: string; code: string; nameEn: string; nameAr: string; isActive: boolean }

export interface Payment {
  id: string; transactionId: string; kind: "PAYMENT" | "REVERSAL"; status: "COMPLETED" | "REVERSED"; memberId: string; amount: Money; paidAt: string;
  reference: string | null; notes: string | null; method: PaymentMethod; member?: { id: string; fullName: string; memberCode: string; phone?: string; email?: string | null };
  recordedByName?: string | null; refundedAmount?: Money; refundableAmount?: Money; unallocatedAmount?: Money;
  allocations?: { id: string; amount: Money; source: string; createdAt: string; invoice: { id: string; invoiceNumber: string; type: string; status: string; total?: Money } }[];
  refunds?: { id: string; refundNumber: string; amount: Money; reason: string; refundedAt: string; method: PaymentMethod; refundedByName?: string | null }[];
  reversesPayment?: { id: string; transactionId: string } | null;
}
