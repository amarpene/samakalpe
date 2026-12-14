import { Suspense, lazy, useEffect, useMemo, useState, useSyncExternalStore, type FormEvent, type ReactNode } from 'react'
import axios from 'axios'
import { QueryClient, QueryClientProvider, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { BrowserRouter, NavLink, Navigate, Route, Routes, useLocation, useNavigate } from 'react-router-dom'
import {
  ArrowDownLeft, ArrowDownRight, ArrowLeftRight, ArrowUpRight, Bell, BriefcaseBusiness, CalendarDays,
  ChartNoAxesCombined, Check, ChevronDown, ChevronLeft, ChevronRight, CircleHelp, CreditCard,
  Download, Ellipsis, Filter, LayoutDashboard, LogOut, Menu, MessageCircle, Moon, Pencil, Plus, Search, Settings,
  Landmark, Sparkles, Sun, Tags, Target, TrendingDown, TrendingUp, Wallet, X,
} from 'lucide-react'
import {
  type Account, type AssistantChatResponse, type AuthUser, type BridgeAccountOption, type Budget, type Category, type FinancialIntelligence,
  type NotificationFeed, type Overview,
  type SavingsGoal, type SavingsGoalContribution, type Theme,
  type Transaction, configureMoneyFormatting, createTransaction, fetchOpenExchangeCurrencies, fetchOpenExchangeRates,
  formatMoney, getErrorMessage, getFormattingLocale, getMoneyFormattingRevision, http, parseMoney, refreshCsrfToken, subscribeMoneyFormatting,
} from './api'

const queryClient = new QueryClient({ defaultOptions: { queries: { retry: 1, staleTime: 30_000 } } })
const INITIAL_DATE = new Date()
const INITIAL_YEAR = INITIAL_DATE.getFullYear()
const INITIAL_MONTH_NUMBER = String(INITIAL_DATE.getMonth() + 1).padStart(2, '0')
const INITIAL_MONTH = `${INITIAL_YEAR}-${INITIAL_MONTH_NUMBER}`
const INITIAL_TODAY = `${INITIAL_MONTH}-${String(INITIAL_DATE.getDate()).padStart(2, '0')}`
const FIRST_OF_MONTH = `${INITIAL_MONTH}-01`
const LAST_OF_MONTH = `${INITIAL_MONTH}-${String(new Date(INITIAL_YEAR, INITIAL_DATE.getMonth() + 1, 0).getDate()).padStart(2, '0')}`
const CashFlowChart = lazy(() => import('./FinancialCharts').then((module) => ({ default: module.CashFlowChart })))
const CategoryBreakdown = lazy(() => import('./FinancialCharts').then((module) => ({ default: module.CategoryBreakdown })))
const navItems = [
  { to: '/', label: 'Vue d’ensemble', icon: LayoutDashboard, end: true },
  { to: '/transactions', label: 'Transactions', icon: ArrowLeftRight },
  { to: '/accounts', label: 'Comptes', icon: Wallet },
  { to: '/currency-converter', label: 'Convertisseur', icon: ArrowLeftRight },
  { to: '/budgets', label: 'Budgets', icon: ChartNoAxesCombined },
  { to: '/goals', label: 'Objectifs', icon: Target },
  { to: '/analytics', label: 'Analyses', icon: Tags },
  { to: '/assistant', label: 'Assistant IA', icon: MessageCircle },
  { to: '/categories', label: 'Catégories & thèmes', icon: Sparkles },
  { to: '/exports', label: 'Exports', icon: Download },
]

function App() {
  return <QueryClientProvider client={queryClient}><BrowserRouter><Samakalpe /></BrowserRouter></QueryClientProvider>
}

function Samakalpe() {
  const [user, setUser] = useState<AuthUser | null>(null)
  const [checking, setChecking] = useState(true)
  const [theme, setTheme] = useState<'light' | 'dark'>(() => localStorage.getItem('samakalpe-theme') === 'dark' ? 'dark' : 'light')
  const [accountPreference, setAccountPreference] = useState<{ userId: string; accountId: string } | null>(null)
  const location = useLocation()
  const navigate = useNavigate()
  const { data: accounts } = useQuery({
    queryKey: ['accounts'],
    queryFn: async () => (await http.get<Account[]>('/accounts')).data,
    enabled: Boolean(user),
  })
  useSyncExternalStore(subscribeMoneyFormatting, getMoneyFormattingRevision, getMoneyFormattingRevision)
  const { data: latestRates, error: latestRatesError } = useQuery({
    queryKey: ['open-exchange-rates'],
    queryFn: fetchOpenExchangeRates,
    staleTime: 60 * 60 * 1000,
    enabled: Boolean(user),
  })
  const exchangeRates = useMemo<Record<string, number>>(() => latestRates?.rates ?? {}, [latestRates?.rates])
  const selectedCurrency = user?.currency ?? 'EUR'
  const rateError = selectedCurrency !== 'EUR' && latestRatesError
    ? getErrorMessage(latestRatesError)
    : selectedCurrency !== 'EUR' && latestRates && !exchangeRates[selectedCurrency]
      ? 'Les taux de change sont indisponibles. Les montants seront affichés après le rétablissement du service.'
    : ''

  useEffect(() => {
    document.documentElement.dataset.theme = theme
    localStorage.setItem('samakalpe-theme', theme)
  }, [theme])

  useEffect(() => {
    if (location.pathname === '/' && new URLSearchParams(location.search).get('bridge') === 'connected') {
      navigate({ pathname: '/accounts', search: '?bridge=connected' }, { replace: true })
    }
  }, [location.pathname, location.search, navigate])

  useEffect(() => {
    document.documentElement.lang = user?.locale ?? 'fr'
    configureMoneyFormatting(user?.currency ?? 'EUR', user?.locale ?? 'fr', exchangeRates)
  }, [user, exchangeRates])

  useEffect(() => {
    void refreshCsrfToken()
      .then(() => http.get<AuthUser>('/auth/me'))
      .then(({ data }) => setUser(data))
      .catch(() => setUser(null))
      .finally(() => setChecking(false))
  }, [])

  if (checking) return <div className="boot-screen"><BrandMark /><span>Chargement de votre espace…</span></div>
  if (!user) return <AuthScreen onAuthenticated={setUser} />
  const preferenceKey = `samakalpe-selected-account:${user.id}`
  const rememberedAccountId = accountPreference?.userId === user.id
    ? accountPreference.accountId
    : localStorage.getItem(preferenceKey) ?? ''
  const activeAccountId = accounts?.some((account) => account.id === rememberedAccountId) ? rememberedAccountId : ''
  const changeSelectedAccount = (accountId: string) => {
    setAccountPreference({ userId: user.id, accountId })
    localStorage.setItem(preferenceKey, accountId)
  }
  return <AppShell user={user} accounts={accounts ?? []} selectedAccountId={activeAccountId} onAccountChange={changeSelectedAccount} onLogout={() => setUser(null)} theme={theme} rateError={rateError} onThemeChange={() => setTheme(theme === 'light' ? 'dark' : 'light')}><Routes>
    <Route path="/" element={<Dashboard selectedAccountId={activeAccountId} />} />
    <Route path="/transactions" element={<TransactionsPage selectedAccountId={activeAccountId} />} />
    <Route path="/accounts" element={<AccountsPage defaultCurrency={user.currency} />} />
    <Route path="/currency-converter" element={<CurrencyConverterPage defaultCurrency={user.currency} />} />
    <Route path="/budgets" element={<BudgetsPage />} />
    <Route path="/goals" element={<GoalsPage />} />
    <Route path="/analytics" element={<AnalyticsPage selectedAccountId={activeAccountId} />} />
    <Route path="/assistant" element={<AssistantPage selectedAccountId={activeAccountId} />} />
    <Route path="/categories" element={<OrganizerPage />} />
    <Route path="/exports" element={<ExportsPage user={user} accounts={accounts ?? []} selectedAccountId={activeAccountId} />} />
    <Route path="/settings" element={<SettingsPage user={user} onUpdate={setUser} />} />
    <Route path="*" element={<Navigate to="/" replace />} />
  </Routes></AppShell>
}

function BrandMark() {
  return <img className="brand-logo" src="/logo-samakalpe.png" alt="Samakalpè" />
}

function AuthScreen({ onAuthenticated }: { onAuthenticated: (user: AuthUser) => void }) {
  const resetToken = new URLSearchParams(window.location.search).get('resetToken') ?? ''
  const [mode, setMode] = useState<'login' | 'register' | 'forgot' | 'reset'>(() => resetToken ? 'reset' : 'login')
  const [notice, setNotice] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [email, setEmail] = useState('')

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setError('')
    setNotice('')
    setBusy(true)
    const values = Object.fromEntries(new FormData(event.currentTarget).entries())
    try {
      if (mode === 'register') {
        await http.post('/auth/register', values)
        setMode('login')
        setNotice('Compte créé. Connectez-vous avec vos identifiants.')
      } else if (mode === 'forgot') {
        const { data } = await http.post<{ message: string }>('/auth/forgot-password', values)
        setNotice(data.message)
      } else if (mode === 'reset') {
        const { data } = await http.post<{ message: string; warning?: string }>('/auth/reset-password', { token: resetToken, password: values.password })
        window.history.replaceState({}, '', window.location.pathname)
        setMode('login')
        setNotice(data.warning ? `${data.message} ${data.warning}` : data.message)
      } else {
        const { data } = await http.post<{ user: AuthUser }>('/auth/login', { email: values.email, password: values.password })
        await refreshCsrfToken()
        onAuthenticated(data.user)
      }
    } catch (requestError) {
      if (mode === 'register' && axios.isAxiosError(requestError) && requestError.response?.status === 409) {
        setMode('login')
        setNotice('Cette adresse a déjà un compte. Connectez-vous ci-dessous ou réinitialisez votre mot de passe.')
      } else {
        setError(getErrorMessage(requestError))
      }
    } finally {
      setBusy(false)
    }
  }

  return <main className="auth-page">
    <section className="auth-story">
      <div className="auth-brand"><BrandMark /></div>
      <div className="story-content"><div className="eyebrow"><span className="eyebrow-dot" /> VOTRE ARGENT, VOTRE VISION</div><h1>Chaque centime<br />a son histoire.</h1><p>Une vision claire de vos finances pour prendre de meilleures décisions, aujourd’hui et demain.</p>
        <div className="story-stats"><div><strong>+ clair</strong><span>Une vue sur tout</span></div><i /><div><strong>100 % clair</strong><span>Vos données sont en sécurité</span></div></div></div>
      <div className="auth-quote"><span>“</span><p>La sérénité financière commence par la clarté.</p></div><span className="auth-orbit orbit-one" /><span className="auth-orbit orbit-two" />
    </section>
    <section className="auth-form-side"><div className="auth-form-wrap">
      <div className="auth-mobile-brand"><BrandMark /></div>
      <div className="auth-heading"><span className="eyebrow">ESPACE PERSONNEL</span><h2>{mode === 'register' ? 'Créer votre compte' : mode === 'forgot' ? 'Mot de passe oublié ?' : mode === 'reset' ? 'Choisir un nouveau mot de passe' : 'Ravi de vous revoir'}</h2><p>{mode === 'register' ? 'Tout commence par une vue plus claire.' : mode === 'forgot' ? 'Nous vous enverrons un lien de réinitialisation si un compte correspond à cette adresse.' : mode === 'reset' ? 'Choisissez un mot de passe fort, d’au moins 12 caractères.' : 'Connectez-vous pour retrouver votre espace financier.'}</p></div>
      <form onSubmit={submit} className="auth-form">
        {mode === 'register' && <div className="form-grid"><Field label="Prénom"><input name="firstName" required autoComplete="given-name" placeholder="Camille" /></Field><Field label="Nom"><input name="lastName" required autoComplete="family-name" placeholder="Martin" /></Field></div>}
        {mode !== 'reset' && <Field label="Adresse e-mail"><input name="email" type="email" autoComplete="email" required placeholder="vous@exemple.fr" value={email} onChange={(event) => setEmail(event.target.value)} /></Field>}
        {(mode === 'login' || mode === 'register' || mode === 'reset') && <Field label="Mot de passe"><input name="password" type="password" minLength={mode === 'login' ? 1 : 12} autoComplete={mode === 'login' ? 'current-password' : 'new-password'} required placeholder={mode === 'login' ? 'Votre mot de passe' : '12 caractères minimum'} /></Field>}
        {notice && <div className="notice-success"><Check size={16} />{notice}</div>}{error && <div className="notice-error">{error}</div>}
        <button className="button button-primary auth-submit" disabled={busy}>{busy ? 'Un instant…' : mode === 'register' ? 'Créer mon compte' : mode === 'forgot' ? 'Envoyer le lien' : mode === 'reset' ? 'Modifier le mot de passe' : 'Se connecter'}<ArrowUpRight size={17} /></button>
      </form>
      {mode === 'login' && <p className="auth-switch"><button onClick={() => { setMode('forgot'); setError(''); setNotice('') }}>Mot de passe oublié ?</button></p>}
      <p className="auth-switch">{mode === 'register' ? 'Déjà inscrit ?' : mode === 'login' ? 'Vous découvrez samakalpè ?' : 'Vous vous souvenez de votre mot de passe ?'} <button onClick={() => { setMode(mode === 'register' || mode === 'forgot' || mode === 'reset' ? 'login' : 'register'); setError(''); setNotice('') }}>{mode === 'register' || mode === 'forgot' || mode === 'reset' ? 'Se connecter' : 'Créer un compte'}</button></p>
      <div className="auth-safe"><span><Check size={13} /></span> Connexion sécurisée · Données protégées</div>
    </div><footer className="auth-footer"><span>© {INITIAL_YEAR} samakalpè</span><a href="mailto:peneamar11@gmail.com">Besoin d’aide ?</a></footer></section>
  </main>
}

function AppShell({ children, user, accounts, selectedAccountId, onAccountChange, onLogout, theme, rateError, onThemeChange }: { children: ReactNode; user: AuthUser; accounts: Account[]; selectedAccountId: string; onAccountChange: (accountId: string) => void; onLogout: () => void; theme: 'light' | 'dark'; rateError: string; onThemeChange: () => void }) {
  const [mobileOpen, setMobileOpen] = useState(false)
  const [notificationsOpen, setNotificationsOpen] = useState(false)
  const location = useLocation()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const pageTitle = navItems.find((item) => item.to === location.pathname)?.label ?? (location.pathname === '/settings' ? 'Paramètres' : 'Votre espace')
  const initials = `${user.firstName[0] ?? ''}${user.lastName[0] ?? ''}`.toUpperCase()
  const { data: notificationFeed, isLoading: notificationsLoading, error: notificationsError } = useQuery({
    queryKey: ['notifications'],
    queryFn: async () => (await http.get<NotificationFeed>('/notifications')).data,
    refetchInterval: 60_000,
  })
  const markNotificationRead = useMutation({
    mutationFn: (id: string) => http.post(`/notifications/${id}/read`),
    onSuccess: async () => { await queryClient.invalidateQueries({ queryKey: ['notifications'] }) },
  })

  async function logout() {
    try {
      await http.post('/auth/logout')
      await refreshCsrfToken()
      queryClient.clear()
      onLogout()
    } catch (error) {
      window.alert(getErrorMessage(error))
    }
  }

  return <div className="app-frame">
    {mobileOpen && <button className="mobile-backdrop" aria-label="Fermer la navigation" onClick={() => setMobileOpen(false)} />}
    <aside className={`sidebar ${mobileOpen ? 'sidebar-open' : ''}`}>
      <button className="sidebar-brand" aria-label="Accueil Samakalpè" onClick={() => navigate('/')}><BrandMark /></button>
      <div className="sidebar-label">ESPACE FINANCIER</div><nav className="side-nav">{navItems.slice(0, 3).map((item) => <NavItem key={item.to} {...item} onClick={() => setMobileOpen(false)} />)}</nav>
      <div className="sidebar-label section-label">PILOTAGE</div><nav className="side-nav">{navItems.slice(3).map((item) => <NavItem key={item.to} {...item} onClick={() => setMobileOpen(false)} />)}</nav>
      <div className="sidebar-spacer" />
      <div className="sidebar-tip"><div className="tip-icon"><Sparkles size={16} /></div><strong>Un pas à la fois.</strong><p>Chaque petit suivi compte pour une meilleure vision.</p><button onClick={() => navigate('/analytics')}>Découvrir mes analyses <ArrowUpRight size={13} /></button></div>
      <div className="sidebar-bottom">
        <NavLink to="/settings" className={({ isActive }) => `nav-link settings-link ${isActive ? 'active' : ''}`} onClick={() => setMobileOpen(false)}><Settings size={17} /><span>Paramètres</span></NavLink>
        <div className="sidebar-profile"><button className="sidebar-logout" type="button" onClick={() => void logout()}><LogOut size={15} /><span>Déconnexion</span></button></div>
      </div>
    </aside>
    <main className="main-area"><header className="topbar"><div className="topbar-left"><button className="icon-button mobile-menu" onClick={() => setMobileOpen(true)} aria-label="Ouvrir la navigation"><Menu size={19} /></button><div className="breadcrumbs"><span>Mon espace</span><ChevronRight size={14} /><strong>{pageTitle}</strong></div></div>
      <div className="topbar-actions">{accounts.length > 1 && <label className="account-scope"><CreditCard size={14} /><span>Compte</span><select aria-label="Compte utilisé pour les analyses et les transactions" value={selectedAccountId} onChange={(event) => onAccountChange(event.target.value)}><option value="">Tous les comptes</option>{accounts.map((account) => <option key={account.id} value={account.id}>{account.name}</option>)}</select></label>}<div className="today-pill"><CalendarDays size={14} />{new Intl.DateTimeFormat(getFormattingLocale(), { day: 'numeric', month: 'short' }).format(INITIAL_DATE)}</div><button className="icon-button" onClick={onThemeChange} title={theme === 'light' ? 'Activer le thème sombre' : 'Activer le thème clair'}>{theme === 'light' ? <Moon size={17} /> : <Sun size={17} />}</button><div className="notification-wrap"><button className="icon-button notification-button" aria-label={`Notifications${notificationFeed?.unreadCount ? `, ${notificationFeed.unreadCount} non lue(s)` : ''}`} aria-expanded={notificationsOpen} onClick={() => setNotificationsOpen(!notificationsOpen)}><Bell size={17} />{Boolean(notificationFeed?.unreadCount) && <span className="notification-count">{notificationFeed!.unreadCount > 99 ? '99+' : notificationFeed!.unreadCount}</span>}</button>{notificationsOpen && <section className="notification-panel" aria-label="Notifications"><header className="notification-panel-heading"><strong>Notifications</strong><span>{notificationFeed?.unreadCount ?? 0} non lue(s)</span></header>{notificationsLoading ? <p className="notification-empty">Chargement…</p> : notificationsError ? <p className="notification-error">{getErrorMessage(notificationsError)}</p> : notificationFeed?.items.length ? <div className="notification-list">{notificationFeed.items.map((item) => <button key={item.id} className={`notification-item ${item.readAt ? '' : 'notification-unread'}`} onClick={() => { if (!item.readAt) markNotificationRead.mutate(item.id) }} disabled={markNotificationRead.isPending}><strong>{item.title}</strong><span>{item.message}</span><time dateTime={item.createdAt}>{new Intl.DateTimeFormat(getFormattingLocale(), { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(item.createdAt))}</time></button>)}</div> : <p className="notification-empty">Aucune notification pour le moment.</p>}</section>}</div><button className="avatar top-avatar" type="button" title="Modifier mes informations personnelles" aria-label="Ouvrir mes informations personnelles" onClick={() => navigate('/settings')}>{initials || 'F'}</button></div>
    </header><div className="page-content">{rateError && user.currency !== 'EUR' && <ErrorBanner message={rateError} />}{children}</div><footer className="app-footer"><span>samakalpè · Vos finances, en clair.</span><span><CircleHelp size={13} /> Vos données restent privées et sécurisées.</span></footer></main>
  </div>
}

function NavItem({ to, label, icon: Icon, end, onClick }: { to: string; label: string; icon: typeof LayoutDashboard; end?: boolean; onClick?: () => void }) {
  return <NavLink to={to} end={end} onClick={onClick} className={({ isActive }) => `nav-link ${isActive ? 'active' : ''}`}><Icon size={17} strokeWidth={1.8} /><span>{label}</span>{label === 'Transactions' && <span className="nav-count">↗</span>}</NavLink>
}

function Dashboard({ selectedAccountId }: { selectedAccountId: string }) {
  const [month, setMonth] = useState(INITIAL_MONTH)
  const queryClient = useQueryClient()
  const { data, isLoading, error } = useQuery({ queryKey: ['overview', month, selectedAccountId], queryFn: async () => (await http.get<Overview>('/analytics/overview', { params: { month, accountId: selectedAccountId || undefined } })).data })
  const { data: accounts = [] } = useQuery({ queryKey: ['accounts'], queryFn: async () => (await http.get<Account[]>('/accounts')).data })
  const visibleAccounts = selectedAccountId ? accounts.filter((account) => account.id === selectedAccountId) : accounts
  const { data: categories = [] } = useQuery({ queryKey: ['categories'], queryFn: async () => (await http.get<Category[]>('/categories')).data })
  const [formOpen, setFormOpen] = useState(false)
  const addTransaction = useMutation({ mutationFn: createTransaction, onSuccess: async () => { await queryClient.invalidateQueries(); setFormOpen(false) } })
  const monthLabel = formatMonthLabel(month)

  return <>
    <PageHeading eyebrow="VOTRE SITUATION FINANCIÈRE" title="Bonjour, votre espace est prêt." subtitle="Une vue claire de ce qui entre, sort et reste." action={<button className="button button-primary" onClick={() => setFormOpen(true)}><Plus size={17} /> Nouvelle opération</button>} />
    <section className="period-row"><div><span className="period-dot" /><span>Votre synthèse</span><span className="period-divider">·</span><strong>{capitalize(monthLabel)}</strong></div><div className="period-controls"><button className="icon-button subtle-button" aria-label="Mois précédent" onClick={() => setMonth(shiftMonth(month, -1))}><ChevronLeft size={17} /></button><input aria-label="Mois" type="month" value={month} onChange={(event) => setMonth(event.target.value)} /><button className="icon-button subtle-button" aria-label="Mois suivant" onClick={() => setMonth(shiftMonth(month, 1))}><ChevronRight size={17} /></button></div></section>
    {error && <ErrorBanner message={getErrorMessage(error)} />}
    {isLoading ? <LoadingState /> : data ? <>
      <section className="metric-grid metric-grid-three">
        <MetricCard title={selectedAccountId ? 'Solde du compte' : 'Solde total'} value={formatMoney(data.balanceMinor)} icon={<Wallet size={17} />} detail={selectedAccountId ? (visibleAccounts[0]?.name ?? 'Compte sélectionné') : `${accounts.length} compte${accounts.length > 1 ? 's' : ''} actif${accounts.length > 1 ? 's' : ''}`} tone="blue" prominent />
        <MetricCard title="Revenus du mois" value={formatMoney(data.incomeMinor)} icon={<ArrowDownLeft size={17} />} detail="Entrées d’argent" tone="green" />
        <MetricCard title="Dépenses du mois" value={formatMoney(data.expensesMinor)} icon={<ArrowUpRight size={17} />} detail="Sorties d’argent" tone="rose" />
      </section>
      <section className="dashboard-grid">
        <article className="panel cashflow-panel"><div className="panel-heading"><div><span className="eyebrow">TENDANCE</span><h2>Flux financiers</h2><p>Évolution de vos revenus et dépenses</p></div><div className="chart-legend"><span><i className="legend-income" /> Revenus</span><span><i className="legend-expense" /> Dépenses</span></div></div>
          {data.cashFlow.some((row) => row.income || row.expenses) ? <Suspense fallback={<LoadingState />}><CashFlowChart rows={data.cashFlow} height={258} /></Suspense> : <EmptyChart title="Vos flux apparaîtront ici" copy="Ajoutez une première opération pour voir l’évolution de vos finances." />}
        </article>
        <article className="panel categories-panel"><div className="panel-heading"><div><span className="eyebrow">RÉPARTITION</span><h2>Où va votre argent ?</h2><p>Dépenses par catégorie</p></div><button className="icon-button" title="Voir le détail"><Ellipsis size={19} /></button></div>
          {data.categories.length ? <Suspense fallback={<LoadingState />}><CategoryBreakdown categories={data.categories} /></Suspense> : <EmptyChart title="Pas encore de dépenses" copy="Vos catégories se rempliront au fil de vos opérations." compact />}
        </article>
      </section>
      <section className="lower-grid">
        <article className="panel recent-panel"><div className="panel-heading"><div><span className="eyebrow">VOTRE ACTIVITÉ</span><h2>Opérations récentes</h2></div><NavLink to="/transactions" className="text-link">Tout voir <ArrowUpRight size={14} /></NavLink></div>
          {data.recentTransactions.length ? <TransactionList rows={data.recentTransactions} /> : <EmptyState title="Votre historique commence ici" copy="Ajoutez votre première recette ou dépense pour suivre votre activité." action={<button className="button button-soft" onClick={() => setFormOpen(true)}><Plus size={15} /> Ajouter une opération</button>} />}
        </article>
        <article className="panel account-panel"><div className="panel-heading"><div><span className="eyebrow">VOTRE PATRIMOINE</span><h2>Mes comptes</h2></div><NavLink to="/accounts" className="icon-link" aria-label="Voir les comptes"><ArrowUpRight size={16} /></NavLink></div>
          {visibleAccounts.length ? <div className="account-list">{visibleAccounts.slice(0, 4).map((account) => <div className="account-row" key={account.id}><span className="account-icon" style={{ backgroundColor: `${account.color}18`, color: account.color }}><CreditCard size={16} /></span><span className="account-copy"><strong>{account.name}</strong><small>{account.bankName || accountType(account.type)}</small></span><strong className="account-balance">{formatMoney(account.balanceMinor, account.currency)}</strong></div>)}</div> : <EmptyState title="Aucun compte pour le moment" copy="Créez un compte pour commencer à suivre vos soldes." action={<NavLink className="button button-soft" to="/accounts"><Plus size={15} /> Créer un compte</NavLink>} />}
          {visibleAccounts.length > 0 && <NavLink to="/accounts" className="account-footer">Gérer mes comptes <ArrowUpRight size={14} /></NavLink>}
        </article>
      </section>
    </> : <ErrorBanner message="Les indicateurs n’ont pas pu être chargés." />}
    {formOpen && <TransactionModal accounts={accounts} categories={categories} onClose={() => setFormOpen(false)} onSubmit={(payload) => addTransaction.mutate(payload)} busy={addTransaction.isPending} error={addTransaction.error ? getErrorMessage(addTransaction.error) : ''} />}
  </>
}

function TransactionsPage({ selectedAccountId }: { selectedAccountId: string }) {
  const client = useQueryClient()
  const [search, setSearch] = useState('')
  const [showForm, setShowForm] = useState(false)
  const [editing, setEditing] = useState<Transaction | null>(null)
  const [kind, setKind] = useState('ALL')
  const { data: rows = [], isLoading, error } = useQuery({ queryKey: ['transactions', search, kind, selectedAccountId], queryFn: async () => (await http.get<Transaction[]>('/transactions', { params: { search: search || undefined, type: kind === 'ALL' ? undefined : kind, accountId: selectedAccountId || undefined } })).data })
  const { data: accounts = [] } = useQuery({ queryKey: ['accounts'], queryFn: async () => (await http.get<Account[]>('/accounts')).data })
  const { data: categories = [] } = useQuery({ queryKey: ['categories'], queryFn: async () => (await http.get<Category[]>('/categories')).data })
  const create = useMutation({ mutationFn: createTransaction, onSuccess: async () => { await client.invalidateQueries(); setShowForm(false) } })
  const update = useMutation({ mutationFn: ({ id, payload }: { id: string; payload: Record<string, unknown> }) => http.patch(`/transactions/${id}`, payload), onSuccess: async () => { await client.invalidateQueries(); setEditing(null) } })
  const remove = useMutation({ mutationFn: (id: string) => http.delete(`/transactions/${id}`), onSuccess: () => client.invalidateQueries({ queryKey: ['transactions'] }) })

  return <>
    <PageHeading eyebrow="SUIVI QUOTIDIEN" title="Transactions" subtitle="Retrouvez et organisez toutes vos opérations." action={<button className="button button-primary" onClick={() => setShowForm(true)}><Plus size={17} /> Ajouter une opération</button>} />
    <section className="panel table-panel"><div className="table-toolbar"><div className="search-field"><Search size={16} /><input placeholder="Rechercher une opération…" value={search} onChange={(event) => setSearch(event.target.value)} /></div><label className="filter-select"><Filter size={15} /><select value={kind} onChange={(event) => setKind(event.target.value)}><option value="ALL">Tous les types</option><option value="INCOME">Revenus</option><option value="EXPENSE">Dépenses</option><option value="TRANSFER">Virements</option></select><ChevronDown size={14} /></label></div>
      {(error || update.error || remove.error) && <ErrorBanner message={getErrorMessage(error || update.error || remove.error)} />}{isLoading ? <LoadingState /> : rows.length ? <TransactionList rows={rows} onEdit={setEditing} onDelete={(id) => { if (window.confirm('Supprimer cette opération ?')) remove.mutate(id) }} /> : <EmptyState title={search ? 'Aucun résultat trouvé' : 'Aucune opération enregistrée'} copy={search ? 'Essayez un autre libellé ou vérifiez les filtres.' : 'Ajoutez vos recettes et dépenses pour commencer votre suivi.'} action={!search && <button className="button button-soft" onClick={() => setShowForm(true)}><Plus size={15} /> Ajouter une opération</button>} />}
    </section>
    {(showForm || editing) && <TransactionModal key={editing?.id ?? 'new-transaction'} initial={editing ?? undefined} accounts={accounts} categories={categories} onClose={() => { setShowForm(false); setEditing(null) }} onSubmit={(payload) => editing ? update.mutate({ id: editing.id, payload }) : create.mutate(payload)} busy={editing ? update.isPending : create.isPending} error={editing ? (update.error ? getErrorMessage(update.error) : '') : (create.error ? getErrorMessage(create.error) : '')} />}
  </>
}

function AccountsPage({ defaultCurrency }: { defaultCurrency: string }) {
  const client = useQueryClient()
  const [showForm, setShowForm] = useState(false)
  const [editing, setEditing] = useState<Account | null>(null)
  const [bridgeNotice, setBridgeNotice] = useState('')
  const [bridgeCategoryWarning, setBridgeCategoryWarning] = useState('')
  const [bridgeAccounts, setBridgeAccounts] = useState<BridgeAccountOption[]>([])
  const [selectedBridgeAccountId, setSelectedBridgeAccountId] = useState('')
  const [showBridgePicker, setShowBridgePicker] = useState(false)
  const location = useLocation()
  const navigate = useNavigate()
  const { data: accounts = [], isLoading, error } = useQuery({ queryKey: ['accounts'], queryFn: async () => (await http.get<Account[]>('/accounts')).data })
  const create = useMutation({ mutationFn: (payload: Record<string, unknown>) => http.post('/accounts', payload), onSuccess: async () => { await client.invalidateQueries(); setShowForm(false) } })
  const update = useMutation({ mutationFn: ({ id, payload }: { id: string; payload: Record<string, unknown> }) => http.patch(`/accounts/${id}`, payload), onSuccess: async () => { await client.invalidateQueries(); setEditing(null) } })
  const remove = useMutation({ mutationFn: (id: string) => http.delete(`/accounts/${id}`), onSuccess: () => client.invalidateQueries() })
  const connectBank = useMutation({
    mutationFn: async () => {
      const { data } = await http.post<{ url: string }>('/banking/connect')
      if (typeof data.url !== 'string') throw new Error('Bridge n’a pas fourni de lien de connexion.')
      const url = new URL(data.url)
      if (url.protocol !== 'https:' || url.hostname !== 'connect.bridgeapi.io') {
        throw new Error('Bridge a renvoyé un lien de connexion invalide.')
      }
      return url.href
    },
    onSuccess: (url) => window.location.assign(url),
  })
  const {
    mutate: loadBridgeAccounts,
    error: bridgeAccountsError,
  } = useMutation({
    mutationFn: async () => (await http.get<BridgeAccountOption[]>('/banking/accounts')).data,
    onSuccess: (options) => {
      setBridgeAccounts(options)
      setSelectedBridgeAccountId(options[0]?.accountId ?? '')
      setShowBridgePicker(true)
    },
  })
  const { mutate: synchronizeBridge, error: synchronizationError, isPending: synchronizingBridge } = useMutation({
    mutationFn: async (accountId: string) => (await http.post<{ accountCount: number; transactionCount: number; manualTransactionCount: number; categoryWarning: string | null }>('/banking/sync', { accountId })).data,
    onSuccess: async ({ accountCount, transactionCount, manualTransactionCount, categoryWarning }) => {
      await client.invalidateQueries()
      setShowBridgePicker(false)
      const manualNotice = manualTransactionCount > 0
        ? ` ${manualTransactionCount} opération${manualTransactionCount > 1 ? 's' : ''} manuelle${manualTransactionCount > 1 ? 's' : ''} conservée${manualTransactionCount > 1 ? 's' : ''} et incluse${manualTransactionCount > 1 ? 's' : ''} dans le solde.`
        : ''
      setBridgeNotice(`${accountCount} compte${accountCount > 1 ? 's' : ''} et ${transactionCount} opération${transactionCount > 1 ? 's' : ''} synchronisés.${manualNotice}`)
      setBridgeCategoryWarning(categoryWarning ?? '')
    },
  })

  useEffect(() => {
    if (new URLSearchParams(location.search).get('bridge') !== 'connected') return
    navigate({ pathname: location.pathname, search: '' }, { replace: true })
    loadBridgeAccounts()
  }, [location.pathname, location.search, navigate, loadBridgeAccounts])

  return <>
    <PageHeading eyebrow="VOTRE PATRIMOINE" title="Mes comptes" subtitle="Gérez vos comptes et vos soldes." action={<div className="account-actions"><button className="button button-outline" disabled={connectBank.isPending} onClick={() => connectBank.mutate()}><Landmark size={16} /> {connectBank.isPending ? 'Connexion à Bridge…' : 'Connecter mon compte'}</button><button className="button button-primary" onClick={() => setShowForm(true)}><Plus size={17} /> Ajouter un compte</button></div>} />
    {(error || update.error || remove.error || connectBank.error || bridgeAccountsError || synchronizationError) && <ErrorBanner message={getErrorMessage(error || update.error || remove.error || connectBank.error || bridgeAccountsError || synchronizationError)} />}{bridgeNotice && <div className="notice-success bridge-notice"><Check size={15} />{bridgeNotice}</div>}{bridgeCategoryWarning && <div className="notice-error">{bridgeCategoryWarning}</div>}{isLoading ? <LoadingState /> : accounts.length ? <div className="account-card-grid">{accounts.map((account) => <article className="panel account-card" key={account.id}><div className="account-card-top"><span className="account-icon large" style={{ backgroundColor: `${account.color}18`, color: account.color }}><CreditCard size={19} /></span><div><button className="icon-button" aria-label={`Modifier ${account.name}`} title="Modifier" onClick={() => setEditing(account)}><Pencil size={15} /></button><button className="icon-button" disabled={remove.isPending} aria-label={`Supprimer définitivement ${account.name}`} title="Supprimer définitivement" onClick={() => { if (window.confirm(`Supprimer définitivement « ${account.name} » et toutes les données liées ? Les recettes, dépenses, virements, budgets et mouvements d’épargne associés seront effacés. Les deux côtés des virements concernés seront supprimés. Cette action est irréversible. Si un objectif d’épargne passerait sous zéro, la suppression sera refusée.`)) remove.mutate(account.id) }}><X size={15} /></button></div></div><span className="eyebrow">{accountType(account.type)}</span><h2>{account.name}</h2><p>{account.bankName || 'Compte personnel'} · {account.currency}</p><strong className="account-card-balance">{formatMoney(account.balanceMinor, account.currency)}</strong><div className="account-card-bottom"><span>Solde actuel</span><span className="balance-status"><i /> Actif</span></div></article>)}</div> : <section className="panel"><EmptyState title="Vos comptes, réunis au même endroit" copy="Ajoutez un compte courant, une épargne ou un portefeuille pour calculer votre solde global." action={<button className="button button-soft" onClick={() => setShowForm(true)}><Plus size={15} /> Créer mon premier compte</button>} /></section>}
    {showBridgePicker && <Modal title="Choisir le compte à importer" subtitle="Seules les opérations du compte sélectionné seront synchronisées." onClose={() => setShowBridgePicker(false)}>
      {bridgeAccounts.length ? <div className="modal-form"><Field label="Compte Bridge"><select autoFocus required value={selectedBridgeAccountId} disabled={synchronizingBridge} onChange={(event) => setSelectedBridgeAccountId(event.target.value)}>      {bridgeAccounts.map((option) => <option key={option.accountId} value={option.accountId}>{option.name}{option.identifier ? ` · ${option.identifier}` : ''} · Solde Bridge : {formatMoney(option.bridgeBalanceMinor, option.currency)}</option>)}</select></Field><div className="modal-actions"><button type="button" className="button button-outline" onClick={() => setShowBridgePicker(false)}>Annuler</button><button type="button" className="button button-primary" disabled={!selectedBridgeAccountId || synchronizingBridge} onClick={() => synchronizeBridge(selectedBridgeAccountId)}>{synchronizingBridge ? 'Synchronisation…' : 'Synchroniser ce compte'}<Check size={16} /></button></div></div> : <div className="modal-form"><p className="notice-error">Aucun compte Bridge n’est actuellement accessible. Vérifiez la sélection des comptes dans Bridge.</p><div className="modal-actions"><button type="button" className="button button-outline" onClick={() => setShowBridgePicker(false)}>Fermer</button></div></div>}
    </Modal>}
    {(showForm || editing) && <AccountModal key={editing?.id ?? 'new-account'} initial={editing ?? undefined} defaultCurrency={defaultCurrency} onClose={() => { setShowForm(false); setEditing(null) }} onSubmit={(payload) => editing ? update.mutate({ id: editing.id, payload }) : create.mutate(payload)} busy={editing ? update.isPending : create.isPending} error={editing ? (update.error ? getErrorMessage(update.error) : '') : (create.error ? getErrorMessage(create.error) : '')} />}
  </>
}

function BudgetsPage() {
  const client = useQueryClient()
  const [showForm, setShowForm] = useState(false)
  const [editing, setEditing] = useState<Budget | null>(null)
  const { data: budgets = [], isLoading, error } = useQuery({ queryKey: ['budgets'], queryFn: async () => (await http.get<Budget[]>('/budgets')).data })
  const { data: accounts = [], error: accountsError } = useQuery({ queryKey: ['accounts'], queryFn: async () => (await http.get<Account[]>('/accounts')).data })
  const { data: categories = [], error: categoriesError } = useQuery({ queryKey: ['categories'], queryFn: async () => (await http.get<Category[]>('/categories')).data })
  const create = useMutation({ mutationFn: (payload: Record<string, unknown>) => http.post('/budgets', payload), onSuccess: async () => { await client.invalidateQueries(); setShowForm(false) } })
  const update = useMutation({ mutationFn: ({ id, payload }: { id: string; payload: Record<string, unknown> }) => http.patch(`/budgets/${id}`, payload), onSuccess: async () => { await client.invalidateQueries(); setEditing(null) } })
  const remove = useMutation({ mutationFn: (id: string) => http.delete(`/budgets/${id}`), onSuccess: () => client.invalidateQueries({ queryKey: ['budgets'] }) })
  return <>
    <PageHeading eyebrow="GARDER LE CAP" title="Budgets" subtitle="Définissez un cadre et gardez le contrôle de vos dépenses." action={<button className="button button-primary" onClick={() => setShowForm(true)}><Plus size={17} /> Nouveau budget</button>} />
    <section className="budget-summary"><div className="summary-icon"><ChartNoAxesCombined size={19} /></div><div><span>Vos repères de ce mois</span><strong>{budgets.length} budget{budgets.length > 1 ? 's' : ''} actif{budgets.length > 1 ? 's' : ''}</strong></div><div className="summary-side"><small>Mis à jour en temps réel</small><span><i /> Données synchronisées</span></div></section>
    {error && <ErrorBanner message={getErrorMessage(error)} />}{isLoading ? <LoadingState /> : budgets.length ? <div className="budget-grid">{budgets.map((budget) => {
      const spent = Number(budget.spentMinor); const limit = Number(budget.amountMinor); const percent = limit > 0 ? Math.round((spent / limit) * 100) : 0
      return <article className="panel budget-card" key={budget.id}><div className="budget-title-row"><span className="category-mini"><ChartNoAxesCombined size={17} /></span><span><button className="icon-button" aria-label={`Modifier ${budget.name}`} title="Modifier" onClick={() => setEditing(budget)}><Pencil size={14} /></button><button className="icon-button" aria-label={`Supprimer ${budget.name}`} title="Supprimer" onClick={() => { if (window.confirm(`Supprimer le budget « ${budget.name} » ?`)) remove.mutate(budget.id) }}><X size={15} /></button></span><span className={`budget-state ${percent >= 100 ? 'over' : percent >= 80 ? 'near' : ''}`}>{percent >= 100 ? 'Dépassé' : `${percent}% utilisé`}</span></div><h2>{budget.name}</h2><p>{budget.categoryName || 'Budget global'} · {budget.accountName || 'Tous les comptes (budget antérieur)'} · Jusqu’au {formatDate(budget.endDate)}</p><div className="budget-amount"><strong>{formatMoney(spent)}</strong><span>sur {formatMoney(limit)}</span></div><div className="progress-track"><span className={percent >= 100 ? 'progress-danger' : ''} style={{ width: `${Math.min(percent, 100)}%` }} /></div><div className="budget-foot"><span>Dépensé</span><strong className={limit - spent < 0 ? 'negative-value' : ''}>{formatMoney(limit - spent)} restant</strong></div></article>
    })}</div> : <section className="panel"><EmptyState title="Donnez un cadre à vos dépenses" copy="Créez un budget mensuel pour suivre vos postes de dépenses et anticiper les dépassements." action={<button className="button button-soft" onClick={() => setShowForm(true)}><Plus size={15} /> Définir un budget</button>} /></section>}
    {(accountsError || categoriesError || update.error || remove.error) && <ErrorBanner message={getErrorMessage(accountsError || categoriesError || update.error || remove.error)} />}
    <p className="page-note"><CalendarDays size={14} /> Les budgets affichés incluent la date du jour ({formatDate(INITIAL_TODAY)}).</p>
    {(showForm || editing) && <BudgetModal key={editing?.id ?? 'new-budget'} initial={editing ?? undefined} accounts={accounts} categories={categories} onClose={() => { setShowForm(false); setEditing(null) }} onSubmit={(payload) => editing ? update.mutate({ id: editing.id, payload }) : create.mutate(payload)} busy={editing ? update.isPending : create.isPending} error={editing ? (update.error ? getErrorMessage(update.error) : '') : (create.error ? getErrorMessage(create.error) : '')} />}
  </>
}

function GoalsPage() {
  const client = useQueryClient()
  const [showForm, setShowForm] = useState(false)
  const [editing, setEditing] = useState<SavingsGoal | null>(null)
  const [contributionGoal, setContributionGoal] = useState<SavingsGoal | null>(null)
  const { data: goals = [], isLoading, error } = useQuery({ queryKey: ['goals'], queryFn: async () => (await http.get<SavingsGoal[]>('/savings-goals')).data })
  const { data: accounts = [], isLoading: accountsLoading, error: accountsError } = useQuery({ queryKey: ['accounts'], queryFn: async () => (await http.get<Account[]>('/accounts')).data })
  const create = useMutation({ mutationFn: (payload: Record<string, unknown>) => http.post('/savings-goals', payload), onSuccess: async () => { await client.invalidateQueries(); setShowForm(false) } })
  const update = useMutation({ mutationFn: ({ id, payload }: { id: string; payload: Record<string, unknown> }) => http.patch(`/savings-goals/${id}`, payload), onSuccess: async () => { await client.invalidateQueries({ queryKey: ['goals'] }); setEditing(null) } })
  const remove = useMutation({ mutationFn: (id: string) => http.delete(`/savings-goals/${id}`), onSuccess: () => client.invalidateQueries() })
  const contribute = useMutation({
    mutationFn: ({ id, payload }: { id: string; payload: Record<string, unknown> }) => http.post(`/savings-goals/${id}/contributions`, payload),
    onSuccess: async () => { await client.invalidateQueries(); setContributionGoal(null) },
  })
  const updateContribution = useMutation({
    mutationFn: ({ goalId, contributionId, payload }: { goalId: string; contributionId: string; payload: Record<string, unknown> }) => http.patch(`/savings-goals/${goalId}/contributions/${contributionId}`, payload),
    onSuccess: async () => { await client.invalidateQueries(); setContributionGoal(null) },
  })
  const removeContribution = useMutation({
    mutationFn: ({ goalId, contributionId }: { goalId: string; contributionId: string }) => http.delete(`/savings-goals/${goalId}/contributions/${contributionId}`),
    onSuccess: () => client.invalidateQueries(),
  })
  return <>
    <PageHeading eyebrow="CONSTRUIRE DEMAIN" title="Objectifs d’épargne" subtitle="Transformez vos projets en objectifs concrets." action={<button className="button button-primary" onClick={() => setShowForm(true)}><Plus size={17} /> Nouvel objectif</button>} />
    {(error || update.error || remove.error) && <ErrorBanner message={getErrorMessage(error || update.error || remove.error)} />}{accountsError && <ErrorBanner message={getErrorMessage(accountsError)} />}{isLoading ? <LoadingState /> : goals.length ? <div className="goal-grid">{goals.map((goal) => { const percent = Math.min(Math.round(Number(goal.savedAmountMinor) / Number(goal.targetAmountMinor) * 100), 100); return <article className="panel goal-card" key={goal.id}><div className="goal-top"><span className="goal-icon" style={{ color: goal.color, background: `${goal.color}17` }}><Target size={19} /></span><span><button className="icon-button" aria-label={`Modifier ${goal.name}`} title="Modifier" onClick={() => setEditing(goal)}><Pencil size={14} /></button><button className="icon-button" aria-label={`Supprimer ${goal.name}`} title="Supprimer" onClick={() => { if (window.confirm(`Supprimer « ${goal.name} » et tout son historique ? L’épargne restante sera recréditée aux comptes associés.`)) remove.mutate(goal.id) }}><X size={15} /></button><span className="goal-percent">{percent}% atteint</span></span></div><h2>{goal.name}</h2><p>{goal.description || 'Un projet qui vous tient à cœur.'}</p><div className="goal-values"><strong>{formatMoney(goal.savedAmountMinor)}</strong><span>sur {formatMoney(goal.targetAmountMinor)}</span></div><div className="progress-track goal-progress"><span style={{ width: `${percent}%`, background: goal.color }} /></div><div className="budget-foot"><span>{goal.targetDate ? `Échéance ${formatDate(goal.targetDate)}` : 'Sans date limite'}</span><strong>{formatMoney(Math.max(0, Number(goal.targetAmountMinor) - Number(goal.savedAmountMinor)))} restants</strong></div><button className="button button-soft goal-contribute" onClick={() => setContributionGoal(goal)}><Plus size={14} /> Ajouter un versement</button></article> })}</div> : <section className="panel"><EmptyState title="Un projet en tête ?" copy="Créez un objectif d’épargne et visualisez votre progression vers ce qui compte pour vous." action={<button className="button button-soft" onClick={() => setShowForm(true)}><Plus size={15} /> Ajouter un objectif</button>} /></section>}
    {(showForm || editing) && <GoalModal key={editing?.id ?? 'new-goal'} initial={editing ?? undefined} onClose={() => { setShowForm(false); setEditing(null) }} onSubmit={(payload) => editing ? update.mutate({ id: editing.id, payload }) : create.mutate(payload)} busy={editing ? update.isPending : create.isPending} error={editing ? (update.error ? getErrorMessage(update.error) : '') : (create.error ? getErrorMessage(create.error) : '')} />}
    {contributionGoal && <ContributionModal goal={contributionGoal} accounts={accounts} accountsLoading={accountsLoading} onClose={() => setContributionGoal(null)} onSubmit={(payload, contributionId) => contributionId ? updateContribution.mutate({ goalId: contributionGoal.id, contributionId, payload }) : contribute.mutate({ id: contributionGoal.id, payload })} onDelete={(contributionId) => removeContribution.mutate({ goalId: contributionGoal.id, contributionId })} busy={contribute.isPending || updateContribution.isPending || removeContribution.isPending} error={(contribute.error || updateContribution.error || removeContribution.error) ? getErrorMessage(contribute.error || updateContribution.error || removeContribution.error) : ''} />}
  </>
}

function OrganizerPage() {
  const client = useQueryClient()
  const [tab, setTab] = useState<'categories' | 'themes'>('categories')
  const [showForm, setShowForm] = useState(false)
  const [editing, setEditing] = useState<{ id: string; data: Category | Theme } | null>(null)
  const { data: categories = [], isLoading: loadingCategories, error: categoryError } = useQuery({ queryKey: ['categories'], queryFn: async () => (await http.get<Category[]>('/categories')).data })
  const { data: themes = [], isLoading: loadingThemes, error: themeError } = useQuery({ queryKey: ['themes'], queryFn: async () => (await http.get<Theme[]>('/themes')).data })
  const createCategory = useMutation({ mutationFn: (payload: Record<string, unknown>) => http.post('/categories', payload), onSuccess: async () => { await client.invalidateQueries({ queryKey: ['categories'] }); setShowForm(false) } })
  const createTheme = useMutation({ mutationFn: (payload: Record<string, unknown>) => http.post('/themes', payload), onSuccess: async () => { await client.invalidateQueries({ queryKey: ['themes'] }); setShowForm(false) } })
  const updateCategory = useMutation({ mutationFn: ({ id, payload }: { id: string; payload: Record<string, unknown> }) => http.patch(`/categories/${id}`, payload), onSuccess: async () => { await client.invalidateQueries({ queryKey: ['categories'] }); setEditing(null) } })
  const updateTheme = useMutation({ mutationFn: ({ id, payload }: { id: string; payload: Record<string, unknown> }) => http.patch(`/themes/${id}`, payload), onSuccess: async () => { await client.invalidateQueries({ queryKey: ['themes'] }); setEditing(null) } })
  const archiveCategory = useMutation({ mutationFn: (id: string) => http.delete(`/categories/${id}`), onSuccess: () => client.invalidateQueries({ queryKey: ['categories'] }) })
  const archiveTheme = useMutation({ mutationFn: (id: string) => http.delete(`/themes/${id}`), onSuccess: () => client.invalidateQueries({ queryKey: ['themes'] }) })
  const busy = editing ? (tab === 'categories' ? updateCategory.isPending : updateTheme.isPending) : (tab === 'categories' ? createCategory.isPending : createTheme.isPending)
  const mutationError = editing ? (tab === 'categories' ? updateCategory.error : updateTheme.error) : (tab === 'categories' ? createCategory.error : createTheme.error)
  return <>
    <PageHeading eyebrow="ORGANISER VOS FINANCES" title="Catégories & thèmes" subtitle="Classez vos opérations et suivez les projets qui comptent." action={<button className="button button-primary" onClick={() => setShowForm(true)}><Plus size={17} /> {tab === 'categories' ? 'Nouvelle catégorie' : 'Nouveau thème'}</button>} />
    <div className="organizer-tabs"><button className={tab === 'categories' ? 'selected' : ''} onClick={() => setTab('categories')}>Catégories <span>{categories.length}</span></button><button className={tab === 'themes' ? 'selected' : ''} onClick={() => setTab('themes')}>Thèmes <span>{themes.length}</span></button></div>
    {(categoryError || themeError) && <ErrorBanner message={getErrorMessage(categoryError || themeError)} />}
    {tab === 'categories' ? (
      loadingCategories ? <LoadingState /> : (
        <section className="panel organizer-list">
          {categories.length ? categories.map((category) => (
            <div className="organizer-row" key={category.id}>
              <span className="category-mini" style={{ backgroundColor: `${category.color}18`, color: category.color }}><Tags size={17} /></span>
              <span className="organizer-copy">
                <strong>{category.name}</strong>
                <small>{category.type === 'INCOME' ? 'Revenu' : category.type === 'EXPENSE' ? 'Dépense' : 'Revenu et dépense'}{category.isBridge ? ' · Bridge' : category.isSystem ? ' · Par défaut' : ''}</small>
              </span>
              {!category.isSystem && <>
                <button className="icon-button" aria-label={`Modifier ${category.name}`} onClick={() => setEditing({ id: category.id, data: category })}><Pencil size={14} /></button>
                <button className="icon-button" aria-label={`Archiver ${category.name}`} onClick={() => { if (window.confirm(`Archiver « ${category.name} » ?`)) archiveCategory.mutate(category.id) }}><X size={15} /></button>
              </>}
            </div>
          )) : <EmptyState title="Aucune catégorie" copy="Créez une catégorie pour organiser vos opérations." />}
        </section>
      )
    ) : (
      loadingThemes ? <LoadingState /> : (
        <section className="organizer-theme-grid">
          {themes.length ? themes.map((theme) => (
            <article className="panel organizer-theme" key={theme.id}>
              <div className="goal-top">
                <span className="goal-icon" style={{ color: theme.color, background: `${theme.color}17` }}><Sparkles size={18} /></span>
                <div>
                  <button className="icon-button" aria-label={`Modifier ${theme.name}`} onClick={() => setEditing({ id: theme.id, data: theme })}><Pencil size={14} /></button>
                  <button className="icon-button" aria-label={`Archiver ${theme.name}`} onClick={() => { if (window.confirm(`Archiver « ${theme.name} » ?`)) archiveTheme.mutate(theme.id) }}><X size={15} /></button>
                </div>
              </div>
              <h2>{theme.name}</h2>
              <p>{theme.description || 'Suivez ensemble les opérations liées à ce projet.'}</p>
              <div className="theme-totals"><span>Dépenses<strong>{formatMoney(theme.expensesMinor)}</strong></span><span>Revenus<strong>{formatMoney(theme.incomeMinor)}</strong></span></div>
              {(theme.startDate || theme.endDate) && <small className="theme-dates">{theme.startDate ? formatDate(theme.startDate) : 'Sans date de début'} – {theme.endDate ? formatDate(theme.endDate) : 'Sans date de fin'}</small>}
            </article>
          )) : <div className="panel"><EmptyState title="Aucun thème pour le moment" copy="Créez un thème pour regrouper les opérations liées à un projet, un voyage ou un événement." /></div>}
        </section>
      )
    )}
    {(archiveCategory.error || archiveTheme.error || mutationError) && <ErrorBanner message={getErrorMessage(archiveCategory.error || archiveTheme.error || mutationError)} />}
    {(showForm || editing) && <OrganizerModal kind={tab} initial={editing?.data} onClose={() => { setShowForm(false); setEditing(null) }} onSubmit={(payload) => editing ? (tab === 'categories' ? updateCategory.mutate({ id: editing.id, payload }) : updateTheme.mutate({ id: editing.id, payload })) : tab === 'categories' ? createCategory.mutate(payload) : createTheme.mutate(payload)} busy={busy} error={mutationError ? getErrorMessage(mutationError) : ''} />}
  </>
}

function ExportsPage({ user, accounts, selectedAccountId }: { user: AuthUser; accounts: Account[]; selectedAccountId: string }) {
  const [requestError, setRequestError] = useState('')
  async function downloadPdf() {
    setRequestError('')
    try {
      const logoResponse = await fetch('/logo-samakalpe.png')
      if (!logoResponse.ok) throw new Error('Le logo Samakalpè n’a pas pu être chargé.')
      const logo = await blobToDataUrl(await logoResponse.blob())
      const exportAccountId = selectedAccountId || (accounts.length === 1 ? accounts[0]?.id ?? '' : '')
      if (!exportAccountId) {
        throw new Error('Sélectionnez un compte avant d’exporter le relevé.')
      }
      const account = accounts.find((item) => item.id === exportAccountId)
      const [{ data }, { data: transactions }] = await Promise.all([
        http.get<Overview>('/analytics/overview', {
          params: { month: INITIAL_MONTH, accountId: exportAccountId },
        }),
        http.get<Transaction[]>('/transactions', {
          params: {
            limit: 1000,
            dateFrom: FIRST_OF_MONTH,
            dateTo: LAST_OF_MONTH,
            accountId: exportAccountId,
          },
        }),
      ])
      const [{ jsPDF }, { default: autoTable }] = await Promise.all([import('jspdf'), import('jspdf-autotable')])
      const doc = new jsPDF({ orientation: 'landscape', unit: 'mm', format: 'a4' })
      doc.setProperties({ title: `Relévé de compte — ${INITIAL_MONTH}` })
      doc.setFont('helvetica')
      doc.addImage(logo, 'PNG', 14, 10, 55, 28)
      doc.setFontSize(18)
      doc.text('RELEVÉ DE COMPTE', 148.5, 18, { align: 'center' })
      doc.setFontSize(10)
      doc.text(`Du ${formatDate(FIRST_OF_MONTH)} au ${formatDate(LAST_OF_MONTH)}`, 148.5, 25, { align: 'center' })
      doc.setFontSize(8)
      doc.setFont('helvetica', 'bold')
      doc.text('TITULAIRE', 283, 11, { align: 'right' })
      doc.setFont('helvetica', 'normal')
      doc.text(`${user.firstName} ${user.lastName}`, 283, 18, { align: 'right' })
      doc.text(user.email, 283, 24, { align: 'right' })
      doc.text(`Réf. client : ${user.id}`, 283, 30, { align: 'right' })

      doc.setFillColor(245, 247, 250)
      doc.setDrawColor(214, 222, 230)
      doc.roundedRect(14, 43, 269, 25, 2, 2, 'FD')
      doc.setFontSize(8)
      doc.setFont('helvetica', 'bold')
      doc.text('COMPTE', 20, 51)
      doc.setFont('helvetica', 'normal')
      doc.text(account ? account.name : 'Tous les comptes', 20, 58)
      doc.text(account ? `${accountType(account.type)} · ${account.currency}` : `Vue consolidée · ${user.currency}`, 20, 64)
      doc.setFont('helvetica', 'bold')
      doc.text('RÉFÉRENCE', 148, 51)
      doc.setFont('helvetica', 'normal')
      doc.text(account?.id ?? 'Tous les comptes', 148, 58)
      doc.text(`Émis le ${formatDate(new Date())}`, 148, 64)

      autoTable(doc, {
        startY: 73,
        head: [['Indicateur', 'Montant']],
        body: [
          //['Solde initial', formatPdfMoney(data.openingBalanceMinor)],
          ['Dépenses', formatPdfMoney(data.expensesMinor)],
          ['Revenus', formatPdfMoney(data.incomeMinor)],
          ['Solde final', formatPdfMoney(data.balanceMinor)],
        ],
        theme: 'grid',
        tableWidth: 120,
        margin: { left: 14, right: 14 },
        styles: { font: 'helvetica', fontSize: 10, cellPadding: 3, overflow: 'ellipsize' },
        headStyles: { fillColor: [41, 65, 87], textColor: 255, fontStyle: 'bold' },
        columnStyles: {
          0: { cellWidth: 60 },
          1: { cellWidth: 60, halign: 'right' },
        },
      })
      const summaryFinalY = (doc as typeof doc & { lastAutoTable: { finalY: number } }).lastAutoTable.finalY
      doc.setFontSize(12)
      doc.setFont('helvetica', 'bold')
      doc.text(`Détail des opérations`, 14, summaryFinalY + 12)
      autoTable(doc, {
        startY: summaryFinalY + 16,
        head: [['Date', 'Opération', 'Compte', 'Catégorie', 'Moyen', 'Débit', 'Crédit']],
        body: transactions.map((item) => {
          const [debit, credit] = transactionDebitCredit(item, exportAccountId)
          return [
            formatDate(item.transactionDate),
            item.description ? `${item.label}\n${item.description}` : item.label,
            item.transferAccountName ? `${item.accountName} -> ${item.transferAccountName}` : item.accountName,
            item.categoryName || 'Sans catégorie',
            paymentMethodLabel(item.paymentMethod),
            debit,
            credit,
          ]
        }),
        theme: 'grid',
        showHead: 'everyPage',
        pageBreak: 'auto',
        rowPageBreak: 'avoid',
        tableWidth: 269,
        margin: { left: 14, right: 14, top: 14, bottom: 14 },
        styles: { font: 'helvetica', fontSize: 7, cellPadding: 2, overflow: 'linebreak', valign: 'top' },
        headStyles: { fillColor: [41, 65, 87], textColor: 255, fontStyle: 'bold', fontSize: 7 },
        alternateRowStyles: { fillColor: [242, 246, 249] },
        columnStyles: {
          0: { cellWidth: 23 },
          1: { cellWidth: 65 },
          2: { cellWidth: 48 },
          3: { cellWidth: 32 },
          4: { cellWidth: 32 },
          5: { cellWidth: 38, halign: 'right' },
          6: { cellWidth: 38, halign: 'right' },
        },
      })
      addPdfFooter(doc)
      doc.save(`samakalpe-rapport-${INITIAL_TODAY}.pdf`)
    } catch (error) { setRequestError(getErrorMessage(error)) }
  }
  return <>
    <PageHeading eyebrow="VOS DONNÉES, VOTRE CONTRÔLE" title="Exporter vos données" subtitle="Téléchargez vos opérations ou vos rapports." />
    {requestError && <ErrorBanner message={requestError} />}
    <div className="export-grid export-grid-single">
      <section className="panel export-card"><span className="settings-icon"><Download size={19} /></span><h2>Exporter vos données</h2><p>Téléchargez un relevé bancaire PDF du mois en cours, avec les informations du titulaire, le compte et le détail de chaque opération.</p><div className="export-actions"><button className="button button-soft" onClick={() => void downloadPdf()}><Download size={15} /> Rapport PDF</button></div></section></div>
  </>
}

function AnalyticsPage({ selectedAccountId }: { selectedAccountId: string }) {
  const month = INITIAL_MONTH
  const { data, isLoading, error } = useQuery({ queryKey: ['overview', month, selectedAccountId], queryFn: async () => (await http.get<Overview>('/analytics/overview', { params: { month, accountId: selectedAccountId || undefined } })).data })
  const intelligenceQuery = useQuery({
    queryKey: ['intelligence', month, selectedAccountId],
    queryFn: async () => (await http.get<FinancialIntelligence>('/analytics/intelligence', { params: { month, accountId: selectedAccountId || undefined } })).data,
  })
  const intelligence = intelligenceQuery.data
  return <>
    <PageHeading eyebrow="PRENDRE DU RECUL" title="Analyses financières" subtitle="Comprenez les tendances derrière vos habitudes." />
    {(error || intelligenceQuery.error) && <ErrorBanner message={getErrorMessage(error || intelligenceQuery.error)} />}
    {isLoading || intelligenceQuery.isLoading ? <LoadingState /> : data && intelligence && <>
      <section className="metric-grid analysis-metrics">
        <MetricCard title="Revenus" value={formatMoney(data.incomeMinor)} icon={<TrendingUp size={17} />} detail="Ce mois-ci" tone="green" />
        <MetricCard title="Dépenses" value={formatMoney(data.expensesMinor)} icon={<TrendingDown size={17} />} detail="Ce mois-ci" tone="rose" />
        <MetricCard title="Taux d’épargne" value={intelligence.indicators.savingsRate === null ? '—' : `${intelligence.indicators.savingsRate}%`} icon={<Target size={17} />} detail="Part des revenus restant" tone="violet" />
        <MetricCard title="Solde projeté" value={formatMoney(intelligence.forecast.months[2]?.projectedBalanceMinor ?? intelligence.forecast.currentBalanceMinor)} icon={<ChartNoAxesCombined size={17} />} detail="Dans trois mois" tone="blue" />
      </section>
      <div className="dashboard-grid analytics-charts">
        <article className="panel cashflow-panel">
          <div className="panel-heading"><div><span className="eyebrow">SIX DERNIERS MOIS</span><h2>Revenus et dépenses</h2></div></div>
          {data.cashFlow.some((row) => row.income || row.expenses) ? <Suspense fallback={<LoadingState />}><CashFlowChart rows={data.cashFlow} height={300} /></Suspense> : <EmptyChart title="Il n’y a pas encore de données" copy="Les tendances s’afficheront après vos premières opérations." />}
        </article>
        <article className="panel categories-panel">
          <div className="panel-heading"><div><span className="eyebrow">CE MOIS-CI</span><h2>Répartition des dépenses</h2></div></div>
          {data.categories.length ? <Suspense fallback={<LoadingState />}><CategoryBreakdown categories={data.categories} /></Suspense> : <EmptyChart title="Aucune dépense à analyser" copy="Votre répartition par catégorie apparaîtra ici." compact />}
        </article>
      </div>
      <div className="intelligence-grid">
        <article className="panel intelligence-panel">
          <div className="panel-heading"><div><span className="eyebrow">RECOMMANDATIONS</span><h2>Votre prochain meilleur geste</h2></div><Sparkles size={18} /></div>
          <div className="recommendation-list">
            {intelligence.recommendations.map((recommendation) => <div className={`recommendation-row priority-${recommendation.priority}`} key={recommendation.title}>
              <span className="recommendation-dot" />
              <div><strong>{recommendation.title}</strong><p>{recommendation.message}</p></div>
            </div>)}
          </div>
        </article>
        <article className="panel intelligence-panel">
          <div className="panel-heading"><div><span className="eyebrow">HABITUDES</span><h2>Ce que vos dépenses révèlent</h2></div><Tags size={18} /></div>
          <div className="habit-grid">
            <div><span>Catégorie dominante</span><strong>{intelligence.habits.topCategory ?? 'Aucune'}</strong><small>{intelligence.habits.topCategoryShare}% des dépenses</small></div>
            <div><span>Dépenses récurrentes</span><strong>{intelligence.habits.recurringExpenseCount}</strong><small>{formatMoney(intelligence.habits.recurringExpenseMinor)} ce mois-ci</small></div>
            <div><span>Coûts récurrents</span><strong>{intelligence.indicators.fixedCostRatio}%</strong><small>Part des dépenses actuelles</small></div>
            <div><span>Variabilité</span><strong>{intelligence.indicators.expenseVolatility}%</strong><small>Écart des dépenses mensuelles</small></div>
          </div>
        </article>
      </div>
      <div className="intelligence-grid">
        <article className="panel intelligence-panel">
          <div className="panel-heading"><div><span className="eyebrow">ANOMALIES</span><h2>Dépenses à vérifier</h2></div><TrendingDown size={18} /></div>
          {intelligence.anomalies.length ? <div className="anomaly-list">{intelligence.anomalies.map((anomaly) => <div className="anomaly-row" key={anomaly.transactionId}>
            <span className={`anomaly-severity ${anomaly.severity}`}>{anomaly.severity === 'high' ? 'Élevée' : 'À surveiller'}</span>
            <div><strong>{anomaly.title}</strong><p>{anomaly.category} · {anomaly.message}</p></div>
            <b>{formatMoney(anomaly.amountMinor)}</b>
          </div>)}</div> : <p className="intelligence-empty">Aucune dépense inhabituelle détectée sur ce mois.</p>}
        </article>
        <article className="panel intelligence-panel">
          <div className="panel-heading"><div><span className="eyebrow">PRÉVISION</span><h2>Trajectoire à trois mois</h2></div><ChartNoAxesCombined size={18} /></div>
          <div className="forecast-summary"><span>Confiance {intelligence.forecast.confidence === 'high' ? 'élevée' : intelligence.forecast.confidence === 'medium' ? 'moyenne' : 'faible'}</span><strong>{formatMoney(intelligence.forecast.monthlyNetAverageMinor)} / mois</strong></div>
          <div className="forecast-list">{intelligence.forecast.months.map((forecast) => <div key={forecast.period}><span>{formatMonthLabel(forecast.period)}</span><strong>{formatMoney(forecast.projectedBalanceMinor)}</strong></div>)}</div>
          <p className="forecast-disclaimer">Projection basée sur votre moyenne de flux récente. Elle ne remplace pas une prévision bancaire.</p>
        </article>
      </div>
    </>}
  </>
}

function AssistantPage({ selectedAccountId }: { selectedAccountId: string }) {
  type ChatMessage = { id: string; role: 'user' | 'assistant'; content: string }
  const [draft, setDraft] = useState('')
  const [messages, setMessages] = useState<ChatMessage[]>([
    {
      id: 'welcome',
      role: 'assistant',
      content: 'Bonjour. Posez-moi une question sur vos revenus, dépenses, budgets, objectifs ou votre trajectoire financière.',
    },
  ])
  const chat = useMutation({
    mutationFn: async (payload: { message: string; history: { role: 'user' | 'assistant'; content: string }[]; accountId?: string }) =>
      (await http.post<AssistantChatResponse>('/assistant/chat', payload)).data,
  })

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const message = draft.trim()
    if (!message || chat.isPending) return
    const history = messages
      .filter((item) => item.id !== 'welcome')
      .slice(-12)
      .map(({ role, content }) => ({ role, content }))
    const userMessage: ChatMessage = { id: `user-${Date.now()}`, role: 'user', content: message }
    setMessages((current) => [...current, userMessage])
    setDraft('')
    chat.mutate({
      message,
      history,
      accountId: selectedAccountId || undefined,
    }, {
      onSuccess: (response) => setMessages((current) => [...current, {
        id: `assistant-${Date.now()}`,
        role: 'assistant',
        content: response.answer,
      }]),
    })
  }

  const suggestions = [
    'Quelle est ma situation financière ce mois-ci ?',
    'Pourquoi mes dépenses ont-elles augmenté ?',
    'Quels risques budgétaires dois-je surveiller ?',
  ]

  return <>
    <PageHeading eyebrow="ASSISTANT PERSONNEL" title="Parlez à votre assistant financier" subtitle="L’assistant analyse les données de votre espace pour répondre à vos questions." />
    {chat.error && <ErrorBanner message={getErrorMessage(chat.error)} />}
    <section className="panel assistant-card">
      <div className="assistant-context">
        <span><MessageCircle size={15} /> Analyse contextuelle</span>
        <small>{selectedAccountId ? 'Données du compte sélectionné' : 'Données de tous vos comptes'}</small>
      </div>
      <div className="assistant-messages" aria-live="polite">
        {messages.map((item) => <div className={`assistant-message ${item.role}`} key={item.id}>
          <span>{item.role === 'assistant' ? 'Samakalpè' : 'Vous'}</span>
          <p>{item.content}</p>
        </div>)}
        {chat.isPending && <div className="assistant-message assistant"><span>Samakalpè</span><p className="assistant-thinking">Analyse de vos données…</p></div>}
      </div>
      {messages.length === 1 && <div className="assistant-suggestions">
        {suggestions.map((suggestion) => <button type="button" key={suggestion} onClick={() => setDraft(suggestion)}>{suggestion}</button>)}
      </div>}
      <form className="assistant-form" onSubmit={submit}>
        <label htmlFor="assistant-question">Votre question</label>
        <div>
          <textarea
            id="assistant-question"
            value={draft}
            maxLength={4000}
            rows={2}
            disabled={chat.isPending}
            placeholder="Exemple : Où puis-je réduire mes dépenses ?"
            onChange={(event) => setDraft(event.target.value)}
          />
          <button className="button button-primary" type="submit" disabled={chat.isPending || draft.trim() === ''}>
            {chat.isPending ? 'Analyse…' : 'Envoyer'}<ArrowUpRight size={16} />
          </button>
        </div>
        <small>Les réponses sont générées par Claude (Anthropic) à partir des données financières de votre espace. Elles ne constituent pas des conseils financiers personnalisés.</small>
      </form>
    </section>
  </>
}

function CurrencyConverterPage({ defaultCurrency }: { defaultCurrency: string }) {
  const [amount, setAmount] = useState('1')
  const [base, setBase] = useState(defaultCurrency)
  const [quote, setQuote] = useState(defaultCurrency === 'EUR' ? 'USD' : 'EUR')
  const { data: currencies, isLoading: currenciesLoading, error: currenciesError } = useQuery({
    queryKey: ['open-exchange-currencies'],
    queryFn: fetchOpenExchangeCurrencies,
    staleTime: 24 * 60 * 60 * 1000,
  })
  const { data: conversionRates, isLoading: rateLoading, error: rateError } = useQuery({
    queryKey: ['open-exchange-rates'],
    queryFn: fetchOpenExchangeRates,
    staleTime: 60 * 60 * 1000,
  })
  const amountValue = Number(amount)
  const rate = base === quote ? 1 : conversionRates?.rates[quote] && conversionRates.rates[base]
    ? conversionRates.rates[quote] / conversionRates.rates[base]
    : undefined
  const converted = Number.isFinite(amountValue) && amount.trim() !== '' && rate !== undefined && Number.isFinite(rate)
    ? amountValue * rate
    : null
  const formatCurrency = (value: number, currency: string) => new Intl.NumberFormat(getFormattingLocale(), {
    style: 'currency',
    currency,
    maximumFractionDigits: 4,
  }).format(value)

  function swapCurrencies() {
    setBase(quote)
    setQuote(base)
  }

  return <>
    <PageHeading eyebrow="TAUX DE CHANGE" title="Convertisseur de devises" subtitle="Estimez une conversion à partir des derniers taux publiés par Open Exchange Rates." />
    {(currenciesError || rateError) && <ErrorBanner message={getErrorMessage(currenciesError || rateError)} />}
    <section className="panel converter-card">
      <div className="converter-fields">
        <Field label="Montant">
          <input aria-label="Montant à convertir" type="number" min="0" step="any" inputMode="decimal" value={amount} onChange={(event) => setAmount(event.target.value)} />
        </Field>
        <Field label="De">
          <select aria-label="Devise source" value={base} disabled={currenciesLoading || !currencies} onChange={(event) => setBase(event.target.value)}>
            {Object.entries(currencies ?? {}).map(([code, name]) => <option value={code} key={code}>{code} · {name}</option>)}
          </select>
        </Field>
        <button className="icon-button converter-swap" type="button" aria-label="Inverser les devises" onClick={swapCurrencies}><ArrowLeftRight size={17} /></button>
        <Field label="Vers">
          <select aria-label="Devise cible" value={quote} disabled={currenciesLoading || !currencies} onChange={(event) => setQuote(event.target.value)}>
            {Object.entries(currencies ?? {}).map(([code, name]) => <option value={code} key={code}>{code} · {name}</option>)}
          </select>
        </Field>
      </div>
      {currenciesLoading || (rateLoading && base !== quote) ? <LoadingState /> : converted !== null ? <div className="converter-result">
        <span>Résultat estimé</span>
        <strong>{formatCurrency(converted, quote)}</strong>
        <p>{formatCurrency(amountValue, base)} = {formatCurrency(converted, quote)}</p>
        {base !== quote && (rateLoading ? <small>Actualisation du taux…</small> : conversionRates && rate !== undefined && <small>Taux du {formatDate(conversionRates.date)} · 1 {base} = {new Intl.NumberFormat(getFormattingLocale(), { maximumFractionDigits: 6 }).format(rate)} {quote}</small>)}
        {base === quote && <small>Les deux devises sont identiques.</small>}
      </div> : rateError && amount.trim() !== '' && Number.isFinite(amountValue) ? <div className="converter-result"><span>Résultat</span><p>Le taux de conversion est indisponible pour le moment.</p></div> : <div className="converter-result"><span>Résultat</span><p>Saisissez un montant valide pour afficher la conversion.</p></div>}
      <p className="converter-disclaimer">Taux indicatifs de référence, susceptibles de différer des taux appliqués par votre banque.</p>
    </section>
  </>
}

function SettingsPage({ user, onUpdate }: { user: AuthUser; onUpdate: (user: AuthUser) => void }) {
  const { data: currencies, isLoading: currenciesLoading, error: currenciesError } = useQuery({
    queryKey: ['open-exchange-currencies'],
    queryFn: fetchOpenExchangeCurrencies,
    staleTime: 24 * 60 * 60 * 1000,
  })
  const [editing, setEditing] = useState(false)
  const [notice, setNotice] = useState('')
  const [firstName, setFirstName] = useState(user.firstName)
  const [lastName, setLastName] = useState(user.lastName)
  const [email, setEmail] = useState(user.email)
  const [currency, setCurrency] = useState(user.currency)
  const [locale, setLocale] = useState(user.locale)
  const update = useMutation({
    mutationFn: async (payload: { firstName: string; lastName: string; email: string }) =>
      (await http.patch<AuthUser>('/auth/me', payload)).data,
    onSuccess: (updatedUser) => {
      onUpdate(updatedUser)
      setFirstName(updatedUser.firstName)
      setLastName(updatedUser.lastName)
      setEmail(updatedUser.email)
      setEditing(false)
      setNotice('Vos informations personnelles ont été mises à jour.')
    },
  })
  const updatePreferences = useMutation({
    mutationFn: async (preferences: { currency: string; locale: string }) =>
      (await http.patch<AuthUser>('/auth/preferences', preferences)).data,
    onSuccess: (updatedUser) => {
      onUpdate(updatedUser)
      setCurrency(updatedUser.currency)
      setLocale(updatedUser.locale)
      setNotice('Vos préférences ont été enregistrées.')
    },
    onError: (error) => {
      setCurrency(user.currency)
      setLocale(user.locale)
      setNotice(getErrorMessage(error))
    },
  })

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setNotice('')
    update.mutate({ firstName, lastName, email })
  }

  function cancelEdit() {
    setFirstName(user.firstName)
    setLastName(user.lastName)
    setEmail(user.email)
    setEditing(false)
    update.reset()
  }

  const localeNames: Record<string, string> = { fr: 'Français', en: 'English', es: 'Español' }

  return <><PageHeading eyebrow="VOTRE ESPACE" title="Paramètres" subtitle="Gérez les informations associées à votre compte." /><section className="panel settings-card"><div className="settings-title"><span className="settings-icon"><BriefcaseBusiness size={18} /></span><div><h2>Profil personnel</h2><p>Modifiez votre nom et l’adresse e-mail de connexion.</p></div>{!editing && <button className="button button-outline settings-edit" type="button" onClick={() => { setNotice(''); setEditing(true) }}><Pencil size={14} /> Modifier mes informations</button>}</div>
    {editing ? <form className="profile-edit-form" onSubmit={submit}><div className="form-grid"><Field label="Prénom"><input autoComplete="given-name" maxLength={80} required value={firstName} onChange={(event) => setFirstName(event.target.value)} /></Field><Field label="Nom"><input autoComplete="family-name" maxLength={80} required value={lastName} onChange={(event) => setLastName(event.target.value)} /></Field></div><Field label="Adresse e-mail"><input autoComplete="email" type="email" maxLength={180} required value={email} onChange={(event) => setEmail(event.target.value)} /></Field>{update.error && <div className="notice-error">{getErrorMessage(update.error)}</div>}<div className="modal-actions"><button type="button" className="button button-outline" onClick={cancelEdit}>Annuler</button><button className="button button-primary" disabled={update.isPending}>{update.isPending ? 'Enregistrement…' : 'Enregistrer les modifications'}<Check size={16} /></button></div></form> : <div className="settings-fields"><div><small>Prénom et nom</small><strong>{user.firstName} {user.lastName}</strong></div><div><small>Adresse e-mail</small><strong>{user.email}</strong></div><div><small>Fuseau horaire</small><strong>Europe / Paris</strong></div></div>}
    <div className="settings-preferences"><div className="settings-title"><span className="settings-icon"><Settings size={18} /></span><div><h2>Préférences régionales</h2><p>La devise convertit les montants affichés à partir de l’euro ; la langue adapte les formats de date et de nombre.</p></div></div><div className="form-grid preference-fields"><Field label="Devise"><select value={currency} disabled={updatePreferences.isPending || currenciesLoading || !currencies} onChange={(event) => { const nextCurrency = event.target.value; setCurrency(nextCurrency); updatePreferences.mutate({ currency: nextCurrency, locale }) }}><option value={currency}>{currency} · {currencies?.[currency] ?? currency}</option>{Object.entries(currencies ?? {}).filter(([code]) => code !== currency).map(([code, name]) => <option key={code} value={code}>{code} · {name}</option>)}</select></Field><Field label="Langue"><select value={locale} disabled={updatePreferences.isPending} onChange={(event) => { const nextLocale = event.target.value; setLocale(nextLocale); updatePreferences.mutate({ currency, locale: nextLocale }) }}>{Object.entries(localeNames).map(([code, name]) => <option key={code} value={code}>{name}</option>)}</select></Field></div>{currenciesError && <div className="notice-error preference-status">{getErrorMessage(currenciesError)}</div>}{updatePreferences.isPending && <small className="preference-status">Enregistrement des préférences…</small>}</div>
    {notice && <div className={updatePreferences.error ? 'notice-error profile-notice' : 'notice-success profile-notice'}>{!updatePreferences.error && <Check size={15} />}{notice}</div>}<div className="privacy-note"><span><Check size={15} /></span><div><strong>Vos données vous appartiennent</strong><p>Votre espace financier est privé et vos données ne sont partagées avec aucun tiers.</p></div></div></section></>
}

function TransactionModal({ accounts, categories = [], initial, onClose, onSubmit, busy, error }: { accounts: Account[]; categories?: Category[]; initial?: Transaction; onClose: () => void; onSubmit: (payload: Record<string, unknown>) => void; busy: boolean; error: string }) {
  const [validation, setValidation] = useState('')
  const [type, setType] = useState<'EXPENSE' | 'INCOME' | 'TRANSFER'>(initial?.type ?? 'EXPENSE')
  const { data: themes = [] } = useQuery({ queryKey: ['themes'], queryFn: async () => (await http.get<Theme[]>('/themes')).data })
  const today = INITIAL_TODAY
  const relevantCategories = categories.filter((category) => type !== 'TRANSFER' && (category.type === type || category.type === 'BOTH'))
  const categoryNames = new Map(categories.map((category) => [category.id, category.name]))
  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault(); setValidation('')
    const values = new FormData(event.currentTarget); const amount = parseMoney(String(values.get('amount') ?? '')); const accountId = String(values.get('accountId') ?? '')
    if (amount === null) { setValidation('Saisissez un montant valide supérieur à 0,00 €.'); return }
    if (!accountId) { setValidation('Créez d’abord un compte pour enregistrer une opération.'); return }
    const transferAccountId = String(values.get('transferAccountId') ?? '')
    if (type === 'TRANSFER' && (!transferAccountId || accountId === transferAccountId)) { setValidation('Choisissez deux comptes différents.'); return }
    const themeIds = type === 'TRANSFER' ? [] : values.getAll('themeIds').map(String)
    if (themeIds.length > 5) { setValidation('Vous pouvez associer au maximum cinq thèmes à une opération.'); return }
    onSubmit({ label: values.get('label'), amountMinor: amount, type, transactionDate: values.get('transactionDate'), accountId, transferAccountId: type === 'TRANSFER' ? transferAccountId : null, categoryId: type === 'TRANSFER' ? null : values.get('categoryId') || null, themeIds, description: values.get('description'), paymentMethod: type === 'TRANSFER' ? 'TRANSFER' : values.get('paymentMethod') })
  }
  return <Modal title={initial ? 'Modifier l’opération' : 'Nouvelle opération'} subtitle="Enregistrez une recette ou une dépense." onClose={onClose}><form className="modal-form" onSubmit={submit}>
    <div className="type-toggle"><button type="button" className={type === 'EXPENSE' ? 'selected expense-selected' : ''} onClick={() => setType('EXPENSE')}><ArrowUpRight size={15} /> Dépense</button><button type="button" className={type === 'INCOME' ? 'selected income-selected' : ''} onClick={() => setType('INCOME')}><ArrowDownRight size={15} /> Recette</button><button type="button" className={type === 'TRANSFER' ? 'selected transfer-selected' : ''} onClick={() => setType('TRANSFER')}><ArrowLeftRight size={15} /> Virement</button></div>
    <Field label="Libellé"><input name="label" required maxLength={180} defaultValue={initial?.label} placeholder="Ex. Courses du week-end" /></Field>
    <div className="form-grid"><Field label="Montant (€)"><input name="amount" required inputMode="decimal" defaultValue={initial ? minorToInput(initial.amountMinor) : ''} placeholder="0,00" /></Field><Field label="Date"><input name="transactionDate" type="date" defaultValue={initial?.transactionDate ?? today} required /></Field></div>
    <Field label={type === 'TRANSFER' ? 'Compte source' : 'Compte'}><select name="accountId" required defaultValue={initial?.accountId ?? ''}><option value="" disabled>Choisir un compte</option>{accounts.map((account) => <option value={account.id} key={account.id}>{account.name}</option>)}</select></Field>
    {type === 'TRANSFER' ? <Field label="Compte destinataire"><select name="transferAccountId" required defaultValue={initial?.transferAccountId ?? ''}><option value="" disabled>Choisir un compte</option>{accounts.map((account) => <option value={account.id} key={account.id}>{account.name}</option>)}</select></Field> : <div className="form-grid"><Field label="Catégorie"><select name="categoryId" defaultValue={initial?.categoryId ?? ''}><option value="">Sans catégorie</option>{relevantCategories.map((category) => <option value={category.id} key={category.id}>{category.parentId && categoryNames.has(category.parentId) ? `${categoryNames.get(category.parentId)} › ${category.name}` : category.name}</option>)}</select></Field><Field label="Moyen de paiement"><select name="paymentMethod" defaultValue={initial?.paymentMethod ?? 'CARD'}><option value="CARD">Carte</option><option value="TRANSFER">Virement</option><option value="CASH">Espèces</option><option value="DIRECT_DEBIT">Prélèvement</option><option value="BANK">Compte connecté</option></select></Field></div>}
    {type !== 'TRANSFER' && <Field label="Description"><input name="description" defaultValue={initial?.description ?? ''} maxLength={2000} /></Field>}
    {type !== 'TRANSFER' && themes.length > 0 && <Field label="Thèmes (facultatif, Ctrl/Cmd pour en sélectionner plusieurs)"><select name="themeIds" multiple size={Math.min(themes.length, 4)} defaultValue={initial?.themeIds ?? []}>{themes.map((theme) => <option value={theme.id} key={theme.id}>{theme.name}</option>)}</select></Field>}
    {!accounts.length && <div className="notice-error">Aucun compte disponible. Créez un compte avant d’ajouter une opération.</div>}{(validation || error) && <div className="notice-error">{validation || error}</div>}<div className="modal-actions"><button type="button" className="button button-outline" onClick={onClose}>Annuler</button><button className="button button-primary" disabled={busy || !accounts.length}>{busy ? 'Enregistrement…' : initial ? 'Enregistrer les modifications' : 'Enregistrer'}<Check size={16} /></button></div>
  </form></Modal>
}

function AccountModal({ initial, defaultCurrency, onClose, onSubmit, busy, error }: { initial?: Account; defaultCurrency: string; onClose: () => void; onSubmit: (payload: Record<string, unknown>) => void; busy: boolean; error: string }) {
  const [validation, setValidation] = useState('')
  const [currency, setCurrency] = useState(initial?.currency ?? defaultCurrency)
  const { data: currencies, isLoading: currenciesLoading, error: currenciesError } = useQuery({
    queryKey: ['open-exchange-currencies'],
    queryFn: fetchOpenExchangeCurrencies,
    staleTime: 24 * 60 * 60 * 1000,
  })
  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault(); const values = new FormData(event.currentTarget); const value = String(values.get('initialBalance') ?? '0').trim(); const initial = value === '0' || value === '' ? 0 : parseMoney(value)
    if (initial === null) { setValidation('Saisissez un solde initial valide.'); return }
    onSubmit({ name: values.get('name'), type: values.get('type'), bankName: values.get('bankName'), currency: values.get('currency'), initialBalanceMinor: initial, color: '#2479E8' })
  }
  const currencyOptions = currencies ?? {}
  return <Modal title={initial ? 'Modifier le compte' : 'Ajouter un compte'} subtitle="Modifiez les informations de votre compte." onClose={onClose}><form className="modal-form" onSubmit={submit}><Field label="Nom du compte"><input name="name" required maxLength={100} defaultValue={initial?.name} placeholder="Ex. Compte courant" /></Field><div className="form-grid"><Field label="Type de compte"><select name="type" defaultValue={initial?.type ?? 'CURRENT'}><option value="CURRENT">Compte courant</option><option value="SAVINGS">Épargne</option><option value="CASH">Espèces</option><option value="INVESTMENT">Investissement</option></select></Field><Field label="Banque (facultatif)"><input name="bankName" maxLength={100} defaultValue={initial?.bankName ?? ''} placeholder="Ex. Crédit Agricole" /></Field></div><Field label="Devise du compte"><select name="currency" value={currency} disabled={Boolean(initial) || currenciesLoading || !currencies} onChange={(event) => setCurrency(event.target.value)}><option value={currency}>{currency} · {currencyOptions[currency] ?? currency}</option>{!initial && Object.entries(currencyOptions).filter(([code]) => code !== currency).map(([code, name]) => <option value={code} key={code}>{code} · {name}</option>)}</select></Field>{initial?.isBridge ? <p className="page-note">Solde initial nul. Le solde évolue avec les opérations et mouvements comptabilisés sur ce compte.</p> : <Field label={`Solde initial (${currency})`}><input name="initialBalance" inputMode="decimal" defaultValue={initial ? minorToInput(initial.initialBalanceMinor) : '0'} placeholder="0,00" /></Field>}{currenciesError && <div className="notice-error">{getErrorMessage(currenciesError)}</div>}{(validation || error) && <div className="notice-error">{validation || error}</div>}<ModalActions onClose={onClose} busy={busy} label={initial ? 'Enregistrer les modifications' : 'Créer le compte'} /></form></Modal>
}

function BudgetModal({ initial, accounts, categories, onClose, onSubmit, busy, error }: { initial?: Budget; accounts: Account[]; categories: Category[]; onClose: () => void; onSubmit: (payload: Record<string, unknown>) => void; busy: boolean; error: string }) {
  const [validation, setValidation] = useState('')
  function submit(event: FormEvent<HTMLFormElement>) { event.preventDefault(); const values = new FormData(event.currentTarget); const amountMinor = parseMoney(String(values.get('amount') ?? '')); const accountId = String(values.get('accountId') ?? ''); if (!amountMinor) { setValidation('Saisissez un montant valide supérieur à 0,00 €.'); return } if (!accountId) { setValidation('Choisissez le compte auquel rattacher ce budget.'); return } onSubmit({ name: values.get('name'), amountMinor, accountId, categoryId: values.get('categoryId') || null, startDate: values.get('startDate'), endDate: values.get('endDate') }) }
  const expenseCategories = categories.filter((category) => category.type === 'EXPENSE' || category.type === 'BOTH')
  return <Modal title={initial ? 'Modifier le budget' : 'Définir un budget'} subtitle="Choisissez le compte, le montant et la période de suivi." onClose={onClose}><form className="modal-form" onSubmit={submit}><Field label="Nom du budget"><input name="name" required defaultValue={initial?.name} placeholder="Ex. Budget du mois" /></Field><Field label="Compte"><select name="accountId" required defaultValue={initial?.accountId ?? ''}><option value="" disabled>Choisir un compte</option>{accounts.map((account) => <option key={account.id} value={account.id}>{account.name}</option>)}</select></Field><Field label="Catégorie (facultatif)"><select name="categoryId" defaultValue={initial?.categoryId ?? ''}><option value="">Toutes les catégories</option>{expenseCategories.map((category) => <option key={category.id} value={category.id}>{category.name}</option>)}</select></Field><Field label="Montant prévu (€)"><input name="amount" required inputMode="decimal" defaultValue={initial ? minorToInput(initial.amountMinor) : ''} placeholder="0,00" /></Field><div className="form-grid"><Field label="Du"><input name="startDate" type="date" required defaultValue={initial?.startDate ?? FIRST_OF_MONTH} /></Field><Field label="Au"><input name="endDate" type="date" required defaultValue={initial?.endDate ?? LAST_OF_MONTH} /></Field></div>{!accounts.length && <div className="notice-error">Créez un compte avant de définir un budget.</div>}{(validation || error) && <div className="notice-error">{validation || error}</div>}<div className="modal-actions"><button type="button" className="button button-outline" onClick={onClose}>Annuler</button><button className="button button-primary" disabled={busy || !accounts.length}>{busy ? 'Enregistrement…' : initial ? 'Enregistrer les modifications' : 'Créer le budget'}<Check size={16} /></button></div></form></Modal>
}

function GoalModal({ initial, onClose, onSubmit, busy, error }: { initial?: SavingsGoal; onClose: () => void; onSubmit: (payload: Record<string, unknown>) => void; busy: boolean; error: string }) {
  const [validation, setValidation] = useState('')
  function submit(event: FormEvent<HTMLFormElement>) { event.preventDefault(); const values = new FormData(event.currentTarget); const targetAmountMinor = parseMoney(String(values.get('amount') ?? '')); if (!targetAmountMinor) { setValidation('Saisissez un montant cible valide.'); return } onSubmit({ name: values.get('name'), description: values.get('description'), targetAmountMinor, targetDate: values.get('targetDate') || null }) }
  return <Modal title={initial ? 'Modifier l’objectif' : 'Nouvel objectif'} subtitle="Un projet à la fois, à votre rythme." onClose={onClose}><form className="modal-form" onSubmit={submit}><Field label="Nom de l’objectif"><input name="name" required defaultValue={initial?.name} placeholder="Ex. Vacances d’été" /></Field><Field label="Description (facultative)"><input name="description" defaultValue={initial?.description ?? ''} placeholder="Pourquoi cet objectif compte pour vous" /></Field><div className="form-grid"><Field label="Montant cible (€)"><input name="amount" required inputMode="decimal" defaultValue={initial ? minorToInput(initial.targetAmountMinor) : ''} placeholder="0,00" /></Field><Field label="Date cible (facultatif)"><input name="targetDate" type="date" defaultValue={initial?.targetDate ?? ''} /></Field></div>{(validation || error) && <div className="notice-error">{validation || error}</div>}<ModalActions onClose={onClose} busy={busy} label={initial ? 'Enregistrer les modifications' : 'Créer l’objectif'} /></form></Modal>
}

function ContributionModal({ goal, accounts, accountsLoading, onClose, onSubmit, onDelete, busy, error }: { goal: SavingsGoal; accounts: Account[]; accountsLoading: boolean; onClose: () => void; onSubmit: (payload: Record<string, unknown>, contributionId?: string) => void; onDelete: (contributionId: string) => void; busy: boolean; error: string }) {
  const { data: history = [], error: historyError } = useQuery({ queryKey: ['goals', goal.id, 'history'], queryFn: async () => (await http.get<SavingsGoalContribution[]>(`/savings-goals/${goal.id}/history`)).data })
  const [validation, setValidation] = useState('')
  const [editing, setEditing] = useState<SavingsGoalContribution | null>(null)
  const [type, setType] = useState<'CONTRIBUTION' | 'WITHDRAWAL'>('CONTRIBUTION')
  const [accountId, setAccountId] = useState(accounts[0]?.id ?? '')
  const selectedAccountId = editing
    ? (accounts.some((account) => account.id === accountId) ? accountId : '')
    : (accounts.some((account) => account.id === accountId) ? accountId : accounts[0]?.id ?? '')

  function startEditing(entry: SavingsGoalContribution) {
    setEditing(entry)
    setType(Number(entry.amountMinor) < 0 ? 'WITHDRAWAL' : 'CONTRIBUTION')
    setAccountId(entry.accountId && accounts.some((account) => account.id === entry.accountId) ? entry.accountId : '')
    setValidation('')
  }

  function cancelEditing() {
    setEditing(null)
    setType('CONTRIBUTION')
    setAccountId(accounts[0]?.id ?? '')
    setValidation('')
  }

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const values = new FormData(event.currentTarget)
    const amountMinor = parseMoney(String(values.get('amount') ?? ''))
    if (!amountMinor) { setValidation('Saisissez un montant valide supérieur à 0,00 €.'); return }
    if (!selectedAccountId) { setValidation('Choisissez un compte pour effectuer ce transfert.'); return }
    onSubmit({ amountMinor, type, accountId: selectedAccountId, contributionDate: values.get('date'), note: values.get('note') }, editing?.id)
  }
  return <Modal title={editing ? 'Modifier le mouvement' : 'Mouvement sur l’objectif'} subtitle={`Épargne actuelle : ${formatMoney(goal.savedAmountMinor)}`} onClose={onClose}>
    {historyError && <ErrorBanner message={getErrorMessage(historyError)} />}
    <form className="modal-form" key={editing?.id ?? 'new-contribution'} onSubmit={submit}>
    <div className="form-grid"><Field label="Type de mouvement"><select name="type" value={type} onChange={(event) => setType(event.target.value as 'CONTRIBUTION' | 'WITHDRAWAL')}><option value="CONTRIBUTION">Versement</option><option value="WITHDRAWAL">Retrait</option></select></Field><Field label="Montant (€)"><input name="amount" required inputMode="decimal" defaultValue={editing ? minorToInput(Math.abs(Number(editing.amountMinor))) : ''} placeholder="0,00" /></Field></div>
    <Field label={type === 'CONTRIBUTION' ? 'Compte à débiter' : 'Compte à créditer'}><select name="accountId" required value={selectedAccountId} disabled={accountsLoading || accounts.length === 0} onChange={(event) => setAccountId(event.target.value)}><option value="" disabled>{accountsLoading ? 'Chargement des comptes…' : 'Choisir un compte'}</option>{accounts.map((account) => <option key={account.id} value={account.id}>{account.name} · {formatMoney(account.balanceMinor, account.currency)}</option>)}</select></Field>
    <div className="notice-success"><ArrowLeftRight size={15} /> Transfert interne, non compté dans les dépenses. Les versements dépassant le solde du compte seront refusés.</div>
    <div className="form-grid"><Field label="Date"><input name="date" type="date" defaultValue={editing?.contributionDate ?? INITIAL_TODAY} required /></Field><Field label="Note (facultatif)"><input name="note" maxLength={180} defaultValue={editing?.note ?? ''} placeholder="Ex. Virement mensuel" /></Field></div>
    {history.length > 0 && <div className="contribution-history"><strong>Historique des mouvements</strong>{history.map((entry) => <div className="contribution-history-row" key={entry.id}><span>{formatDate(entry.contributionDate)} · {entry.accountName || 'Compte archivé'} · {entry.note || 'Mouvement'}</span><b className={Number(entry.amountMinor) < 0 ? 'negative-value' : 'amount-income'}>{Number(entry.amountMinor) < 0 ? '−' : '+'}{formatMoney(Math.abs(Number(entry.amountMinor)))}</b><span className="contribution-history-actions"><button type="button" className="icon-button" disabled={busy} aria-label={`Modifier le mouvement du ${formatDate(entry.contributionDate)}`} title="Modifier" onClick={() => startEditing(entry)}><Pencil size={13} /></button><button type="button" className="icon-button" disabled={busy} aria-label={`Supprimer le mouvement du ${formatDate(entry.contributionDate)}`} title="Supprimer" onClick={() => { if (window.confirm('Supprimer ce mouvement ? Le solde de l’objectif et du compte sera recalculé.')) onDelete(entry.id) }}><X size={14} /></button></span></div>)}</div>}
    {accounts.length === 0 && !accountsLoading && <div className="notice-error">Créez un compte avant d’effectuer un transfert vers cet objectif.</div>}
    {editing && !selectedAccountId && <div className="notice-success">Le compte d’origine n’est plus disponible. Choisissez un compte actif pour réaffecter ce mouvement.</div>}
    {(validation || error) && <div className="notice-error">{validation || error}</div>}
    <div className="modal-actions"><button type="button" className="button button-outline" onClick={editing ? cancelEditing : onClose}>{editing ? 'Annuler la modification' : 'Fermer'}</button><button className="button button-primary" disabled={busy || accountsLoading || accounts.length === 0}>{busy ? 'Enregistrement…' : editing ? 'Enregistrer les modifications' : 'Enregistrer le transfert'}<Check size={16} /></button></div>
  </form></Modal>
}

function OrganizerModal({ kind, initial, onClose, onSubmit, busy, error }: { kind: 'categories' | 'themes'; initial?: Category | Theme; onClose: () => void; onSubmit: (payload: Record<string, unknown>) => void; busy: boolean; error: string }) {
  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const values = Object.fromEntries(new FormData(event.currentTarget).entries())
    onSubmit(kind === 'categories' ? values : { ...values, startDate: values.startDate || null, endDate: values.endDate || null })
  }
  const category = kind === 'categories'
  const categoryInitial = initial && 'type' in initial ? initial : undefined
  const themeInitial = initial && 'description' in initial ? initial : undefined
  return <Modal title={category ? `${initial ? 'Modifier' : 'Créer'} une catégorie` : `${initial ? 'Modifier' : 'Créer'} un thème`} subtitle={category ? 'Classez les recettes et dépenses.' : 'Regroupez les opérations liées à un projet.'} onClose={onClose}><form className="modal-form" onSubmit={submit}><Field label="Nom"><input name="name" required maxLength={100} defaultValue={initial?.name} placeholder={category ? 'Ex. Santé' : 'Ex. Vacances d’été'} /></Field>{category ? <Field label="Type"><select name="type" defaultValue={categoryInitial?.type ?? 'EXPENSE'}><option value="EXPENSE">Dépense</option><option value="INCOME">Revenu</option><option value="BOTH">Les deux</option></select></Field> : <><Field label="Description"><input name="description" maxLength={2000} defaultValue={themeInitial?.description ?? ''} placeholder="Une courte description (facultatif)" /></Field><div className="form-grid"><Field label="Date de début"><input name="startDate" type="date" defaultValue={themeInitial?.startDate ?? ''} /></Field><Field label="Date de fin"><input name="endDate" type="date" defaultValue={themeInitial?.endDate ?? ''} /></Field></div></>}<Field label="Couleur"><input name="color" type="color" defaultValue={initial?.color ?? (category ? '#94A3B8' : '#6B67E8')} /></Field>{error && <div className="notice-error">{error}</div>}<ModalActions onClose={onClose} busy={busy} label={`${initial ? 'Enregistrer' : 'Créer'} ${category ? 'la catégorie' : 'le thème'}`} /></form></Modal>
}

function ModalActions({ onClose, busy, label }: { onClose: () => void; busy: boolean; label: string }) {
  return <div className="modal-actions"><button type="button" className="button button-outline" onClick={onClose}>Annuler</button><button className="button button-primary" disabled={busy}>{busy ? 'Enregistrement…' : label}<Check size={16} /></button></div>
}

function Modal({ title, subtitle, onClose, children }: { title: string; subtitle: string; onClose: () => void; children: ReactNode }) {
  useEffect(() => { const onKey = (event: KeyboardEvent) => { if (event.key === 'Escape') onClose() }; window.addEventListener('keydown', onKey); return () => window.removeEventListener('keydown', onKey) }, [onClose])
  return <div className="modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose() }}><section className="modal-card" role="dialog" aria-modal="true" aria-labelledby="modal-title"><header className="modal-heading"><div><h2 id="modal-title">{title}</h2><p>{subtitle}</p></div><button className="icon-button" onClick={onClose} aria-label="Fermer"><X size={18} /></button></header>{children}</section></div>
}

function Field({ label, children }: { label: string; children: ReactNode }) {
  return <label className="form-field"><span>{label}</span>{children}</label>
}

function PageHeading({ eyebrow, title, subtitle, action }: { eyebrow: string; title: string; subtitle: string; action?: ReactNode }) {
  return <div className="page-heading"><div><span className="eyebrow">{eyebrow}</span><h1>{title}</h1><p>{subtitle}</p></div>{action}</div>
}

function MetricCard({ title, value, icon, detail, tone, prominent = false }: { title: string; value: string; icon: ReactNode; detail: string; tone: string; prominent?: boolean }) {
  return <article className={`metric-card tone-${tone} ${prominent ? 'metric-prominent' : ''}`}><div className="metric-top"><span>{title}</span><span className="metric-icon">{icon}</span></div><strong className="metric-value">{value}</strong><div className="metric-detail">{prominent ? <span className="detail-pulse" /> : <span className="detail-check"><Check size={11} /></span>}{detail}</div>{prominent && <span className="metric-decoration" />}</article>
}

function TransactionList({ rows, onEdit, onDelete }: { rows: Transaction[]; onEdit?: (row: Transaction) => void; onDelete?: (id: string) => void }) {
  return <div className="transaction-list">{rows.map((row) => { const income = row.type === 'INCOME'; const transfer = row.type === 'TRANSFER'; return <div className="transaction-row" key={row.id}><div className={`transaction-kind ${transfer ? 'kind-transfer' : income ? 'kind-income' : 'kind-expense'}`}>{transfer ? <ArrowLeftRight size={16} /> : income ? <ArrowDownLeft size={17} /> : <ArrowUpRight size={17} />}</div><div className="transaction-primary"><strong>{row.label}</strong><span>{row.categoryName || (transfer ? `Vers ${row.transferAccountName || 'autre compte'}` : 'Sans catégorie')} <i /> {row.accountName}</span></div><span className="transaction-date">{formatDate(row.transactionDate)}</span><strong className={`transaction-amount ${income ? 'amount-income' : transfer ? 'amount-transfer' : ''}`}>{transfer ? '↔ ' : income ? '+' : '−'}{formatMoney(row.amountMinor, row.currency)}</strong>{onEdit && <button className="icon-button" aria-label={`Modifier ${row.label}`} title="Modifier" onClick={() => onEdit(row)}><Pencil size={14} /></button>}{onDelete && <button className="icon-button delete-transaction" aria-label={`Supprimer ${row.label}`} title="Supprimer" onClick={() => onDelete(row.id)}><X size={15} /></button>}</div> })}</div>
}

function EmptyChart({ title, copy, compact = false }: { title: string; copy: string; compact?: boolean }) {
  return <div className={`chart-empty ${compact ? 'compact-empty' : ''}`}><span className="empty-chart-icon"><ChartNoAxesCombined size={18} /></span><strong>{title}</strong><p>{copy}</p></div>
}

function EmptyState({ title, copy, action }: { title: string; copy: string; action?: ReactNode }) {
  return <div className="empty-state"><div className="empty-state-art"><span><Wallet size={22} /></span><i /><i /><i /></div><h3>{title}</h3><p>{copy}</p>{action}</div>
}

function LoadingState() {
  return <div className="loading-state"><span className="spinner" />Chargement de vos données…</div>
}

function ErrorBanner({ message }: { message: string }) {
  return <div className="error-banner"><CircleHelp size={17} /><span>{message}</span></div>
}

function shiftMonth(month: string, offset: number) {
  const date = new Date(`${month}-01T12:00:00`)
  date.setMonth(date.getMonth() + offset)
  return date.toISOString().slice(0, 7)
}

function formatDate(value: string | Date) {
  const date = typeof value === 'string' && value.length === 10 ? new Date(`${value}T12:00:00`) : new Date(value)
  return new Intl.DateTimeFormat(getFormattingLocale(), { day: 'numeric', month: 'short', year: 'numeric' }).format(date)
}

function formatPdfMoney(minor: number | string) {
  const amount = new Intl.NumberFormat('fr-FR', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
    useGrouping: false,
  }).format(Number(minor) / 100)
  return `${amount} EUR`
}

function transactionDebitCredit(item: Transaction, selectedAccountId: string): [string, string] {
  const amount = formatPdfMoney(item.amountMinor)
  if (item.type === 'INCOME') return ['', amount]
  if (item.type === 'EXPENSE') return [amount, '']
  const incoming = Boolean(selectedAccountId && item.transferAccountId === selectedAccountId)
  return incoming ? ['', amount] : [amount, '']
}

function paymentMethodLabel(method?: string) {
  const methods: Record<string, string> = {
    CARD: 'Carte',
    TRANSFER: 'Virement',
    CASH: 'Espèces',
    DIRECT_DEBIT: 'Prélèvement',
    BANK: 'Compte connecté',
  }
  return method ? methods[method] ?? method : 'Non renseigné'
}

async function blobToDataUrl(blob: Blob) {
  return await new Promise<string>((resolve, reject) => {
    const reader = new FileReader()
    reader.onload = () => resolve(String(reader.result))
    reader.onerror = () => reject(new Error('Le logo Samakalpè n’a pas pu être converti.'))
    reader.readAsDataURL(blob)
  })
}

function addPdfFooter(doc: InstanceType<typeof import('jspdf').jsPDF>) {
  const pageCount = doc.getNumberOfPages()
  for (let page = 1; page <= pageCount; page++) {
    doc.setPage(page)
    doc.setDrawColor(214, 222, 230)
    doc.line(14, 199, 283, 199)
    doc.setFont('helvetica', 'normal')
    doc.setFontSize(7)
    doc.setTextColor(90, 102, 115)
    doc.text('Samakalpè · Relevé établi automatiquement', 14, 204)
    doc.text(`Page ${page} / ${pageCount}`, 283, 204, { align: 'right' })
  }
  doc.setTextColor(0, 0, 0)
}

function formatMonthLabel(value: string) {
  const [year, month] = value.split('-')
  const locale = getFormattingLocale()
  const label = new Intl.DateTimeFormat(locale, { month: 'long', year: 'numeric' }).format(new Date(Number(year), Number(month) - 1, 1))
  return capitalize(label)
}

function capitalize(value: string) {
  return value.charAt(0).toLocaleUpperCase(getFormattingLocale()) + value.slice(1)
}

function accountType(value: string) {
  return ({ CURRENT: 'Compte courant', SAVINGS: 'Épargne', CASH: 'Espèces', INVESTMENT: 'Investissement' } as Record<string, string>)[value] ?? value
}

function minorToInput(value: number | string) {
  return (Number(value) / 100).toFixed(2)
}

export default App
