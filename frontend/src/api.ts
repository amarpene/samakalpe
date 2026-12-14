import axios, { type AxiosError, type InternalAxiosRequestConfig } from 'axios'

export const http = axios.create({
  baseURL: '/api/v1',
  withCredentials: true,
  headers: { Accept: 'application/json' },
})

let csrfToken = ''
let csrfRefresh: Promise<void> | null = null

type CsrfRequestConfig = InternalAxiosRequestConfig & { _csrfRetry?: boolean }

http.interceptors.request.use(async (config) => {
  if (!csrfToken) {
    await refreshCsrfToken()
  }
  if (config.method && ['post', 'put', 'patch', 'delete'].includes(config.method.toLowerCase())) {
    config.headers.set('X-CSRF-Token', csrfToken)
  }
  return config
})

http.interceptors.response.use(undefined, async (error: AxiosError<{ error?: string }>) => {
  const config = error.config as CsrfRequestConfig | undefined
  if (error.response?.status !== 403 || error.response.data?.error !== 'Jeton de sécurité absent ou expiré.'
    || !config || config._csrfRetry) {
    return Promise.reject(error)
  }

  config._csrfRetry = true
  await refreshCsrfToken()
  config.headers.set('X-CSRF-Token', csrfToken)
  return http.request(config)
})

export function refreshCsrfToken(): Promise<void> {
  if (!csrfRefresh) {
    csrfRefresh = axios.get<{ token: string }>('/api/v1/auth/csrf', { withCredentials: true })
      .then(({ data }) => { csrfToken = data.token })
      .finally(() => { csrfRefresh = null })
  }

  return csrfRefresh
}

export function getErrorMessage(error: unknown) {
  if (axios.isAxiosError<{ error?: string; message?: string }>(error)) {
    return error.response?.data?.error ?? error.response?.data?.message ?? 'Une erreur est survenue. Réessayez.'
  }
  return 'Une erreur est survenue. Réessayez.'
}

export interface AuthUser {
  id: string
  email: string
  firstName: string
  lastName: string
  currency: string
  locale: string
}

export interface OpenExchangeRates {
  base: string
  date: string
  timestamp: number
  rates: Record<string, number>
}

export async function fetchOpenExchangeCurrencies(): Promise<Record<string, string>> {
  return (await http.get<Record<string, string>>('/currencies')).data
}

export async function fetchOpenExchangeRates(): Promise<OpenExchangeRates> {
  return (await http.get<OpenExchangeRates>('/exchange-rates')).data
}

export interface NotificationItem {
  id: string
  title: string
  message: string
  createdAt: string
  readAt: string | null
}

export interface NotificationFeed {
  items: NotificationItem[]
  unreadCount: number
}

export interface Account {
  id: string
  name: string
  type: string
  bankName: string | null
  currency: string
  color: string
  isBridge: boolean
  initialBalanceMinor: number | string
  balanceMinor: number | string
}

export interface BridgeAccountOption {
  accountId: string
  name: string
  type: string
  currency: string
  bridgeBalanceMinor: number
  identifier: string | null
}

export interface Category {
  id: string
  name: string
  type: 'INCOME' | 'EXPENSE' | 'BOTH'
  color: string
  icon: string
  parentId?: string | null
  isSystem?: boolean
  isBridge?: boolean
}

export interface Theme {
  id: string
  name: string
  description: string | null
  color: string
  icon: string
  startDate: string | null
  endDate: string | null
  expensesMinor: number | string
  incomeMinor: number | string
}

export interface Transaction {
  id: string
  label: string
  type: 'INCOME' | 'EXPENSE' | 'TRANSFER'
  amountMinor: number | string
  currency: string
  transactionDate: string
  accountName: string
  transferAccountName?: string | null
  categoryName: string | null
  accountId?: string
  transferAccountId?: string | null
  categoryId?: string | null
  themeIds?: string[]
  description?: string | null
  paymentMethod?: string
}

export interface Overview {
  month: string
  currency: string
  balanceMinor: number
  openingBalanceMinor: number
  incomeMinor: number
  expensesMinor: number
  savingsRate: number | null
  transactionCount: number
  cashFlow: { period: string; income: number; expenses: number }[]
  categories: { name: string; amount_minor: number; color: string }[]
  recentTransactions: Transaction[]
}

export interface FinancialIntelligence {
  month: string
  currency: string
  indicators: {
    savingsRate: number | null
    expenseRatio: number | null
    monthlyNetAverageMinor: number
    expenseVolatility: number
    fixedCostRatio: number
  }
  habits: {
    topCategory: string | null
    topCategoryShare: number
    recurringExpenseCount: number
    recurringExpenseMinor: number
  }
  anomalies: {
    transactionId: string
    title: string
    category: string
    amountMinor: number
    severity: 'high' | 'medium'
    message: string
  }[]
  recommendations: {
    priority: 'high' | 'medium' | 'low'
    title: string
    message: string
  }[]
  forecast: {
    currentBalanceMinor: number
    monthlyNetAverageMinor: number
    confidence: 'high' | 'medium' | 'low'
    months: { period: string; projectedBalanceMinor: number }[]
  }
}

export interface AssistantChatResponse {
  answer: string
}

export interface Budget {
  id: string
  name: string
  amountMinor: number | string
  spentMinor: number | string
  startDate: string
  endDate: string
  accountId: string | null
  accountName: string | null
  categoryId: string | null
  categoryName: string | null
}

export interface SavingsGoalContribution {
  id: string
  amountMinor: number | string
  contributionDate: string
  note: string | null
  accountId: string | null
  accountName: string | null
}

export interface SavingsGoal {
  id: string
  name: string
  description: string | null
  targetAmountMinor: number | string
  savedAmountMinor: number | string
  targetDate: string | null
  color: string
  status: string
}

const localeCodes: Record<string, string> = { fr: 'fr-FR', en: 'en-US', es: 'es-ES' }
let displayCurrency = 'EUR'
let displayLocale = 'fr'
let exchangeRates: Record<string, number> = { EUR: 1 }
let moneyFormattingRevision = 0
const moneyFormattingListeners = new Set<() => void>()

export function configureMoneyFormatting(currency: string, locale: string, rates: Record<string, number>) {
  displayCurrency = currency
  displayLocale = locale
  exchangeRates = rates
  moneyFormattingRevision += 1
  moneyFormattingListeners.forEach((listener) => listener())
}

export function subscribeMoneyFormatting(listener: () => void) {
  moneyFormattingListeners.add(listener)
  return () => moneyFormattingListeners.delete(listener)
}

export function getMoneyFormattingRevision() {
  return moneyFormattingRevision
}

export function getFormattingLocale() {
  return localeCodes[displayLocale] ?? 'fr-FR'
}

export function getDisplayCurrency() {
  return displayCurrency
}

export function formatMoney(minor: number | string, currency = 'EUR') {
  const amount = Number(minor) / 100
  if (currency === displayCurrency) {
    return new Intl.NumberFormat(getFormattingLocale(), { style: 'currency', currency: displayCurrency }).format(amount)
  }

  const sourceRate = exchangeRates[currency]
  const targetRate = exchangeRates[displayCurrency]
  if (!sourceRate || !targetRate) return '—'
  const convertedAmount = amount / sourceRate * targetRate
  return new Intl.NumberFormat(getFormattingLocale(), { style: 'currency', currency: displayCurrency }).format(convertedAmount)
}

export function createTransaction(payload: Record<string, unknown>) {
  const endpoint = payload.type === 'TRANSFER' ? '/transfers' : '/transactions'
  return http.post(endpoint, payload)
}

export function parseMoney(value: string) {
  const normalized = value.trim().replace(',', '.')
  if (!/^\d+(?:\.\d{1,2})?$/.test(normalized)) return null
  const [whole, fraction = ''] = normalized.split('.')
  const result = Number(whole) * 100 + Number(fraction.padEnd(2, '0'))
  return Number.isSafeInteger(result) && result > 0 ? result : null
}
