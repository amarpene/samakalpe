import { Component, StrictMode, type ErrorInfo, type ReactNode } from 'react'
import { createRoot } from 'react-dom/client'
import './index.css'
import App from './App.tsx'

class AppErrorBoundary extends Component<{ children: ReactNode }, { error: Error | null }> {
  state: { error: Error | null } = { error: null }

  static getDerivedStateFromError(error: Error) {
    return { error }
  }

  componentDidCatch(error: Error, errorInfo: ErrorInfo) {
    console.error('Erreur de rendu samakalpè :', error, errorInfo.componentStack)
  }

  render() {
    if (this.state.error) {
      return <main className="app-crash" role="alert">
        <div className="app-crash-card">
          <span className="eyebrow">UN PROBLÈME EST SURVENU</span>
          <h1>Votre espace n’a pas pu s’afficher.</h1>
          <p>Rechargez la page. Si le problème persiste, transmettez le détail ci-dessous au support.</p>
          <details>
            <summary>Détail technique</summary>
            <pre>{this.state.error.message}</pre>
          </details>
          <button className="button button-primary" onClick={() => window.location.reload()}>Recharger la page</button>
        </div>
      </main>
    }

    return this.props.children
  }
}

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <AppErrorBoundary>
      <App />
    </AppErrorBoundary>
  </StrictMode>,
)
