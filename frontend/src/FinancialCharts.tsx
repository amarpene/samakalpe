import ReactEChartsCore from 'echarts-for-react/esm/core'
import * as echarts from 'echarts/core'
import { LineChart, PieChart } from 'echarts/charts'
import { GridComponent, TooltipComponent } from 'echarts/components'
import { CanvasRenderer } from 'echarts/renderers'
import { type Overview, formatMoney, getFormattingLocale } from './api'

echarts.use([LineChart, PieChart, GridComponent, TooltipComponent, CanvasRenderer])

export function CashFlowChart({ rows, height }: { rows: Overview['cashFlow']; height: number }) {
  const locale = getFormattingLocale()
  const option = {
    grid: { left: 8, right: 12, top: 18, bottom: 8, containLabel: true },
    tooltip: { trigger: 'axis', valueFormatter: (value: number) => formatMoney(value) },
    legend: { show: false },
    xAxis: {
      type: 'category',
      boundaryGap: false,
      data: rows.map((row) => {
        const [year, month] = row.period.split('-')
        return new Intl.DateTimeFormat(locale, { month: 'short' }).format(new Date(Number(year), Number(month) - 1, 1))
      }),
      axisLine: { lineStyle: { color: '#e9edf3' } },
      axisTick: { show: false },
      axisLabel: { color: '#8d96a7', fontSize: 11 },
    },
    yAxis: {
      type: 'value',
      min: 0,
      splitNumber: 4,
      axisLabel: {
        color: '#8d96a7',
        fontSize: 10,
        formatter: (value: number) => formatMoney(value),
      },
      splitLine: { lineStyle: { color: '#f0f2f6', type: 'dashed' } },
    },
    series: [
      { name: 'Revenus', type: 'line', smooth: true, symbol: 'circle', symbolSize: 6, data: rows.map((row) => row.income), lineStyle: { color: '#4B9B70', width: 2.5 }, itemStyle: { color: '#4B9B70', borderColor: '#ffffff', borderWidth: 2 }, areaStyle: { color: 'rgba(75,155,112,.10)' } },
      { name: 'Dépenses', type: 'line', smooth: true, symbol: 'circle', symbolSize: 6, data: rows.map((row) => row.expenses), lineStyle: { color: '#D78377', width: 2.5 }, itemStyle: { color: '#D78377', borderColor: '#ffffff', borderWidth: 2 }, areaStyle: { color: 'rgba(215,131,119,.08)' } },
    ],
  }

  return <ReactEChartsCore echarts={echarts} option={option} style={{ height }} notMerge />
}

export function CategoryBreakdown({ categories }: { categories: Overview['categories'] }) {
  const total = categories.reduce((sum, item) => sum + Number(item.amount_minor), 0)
  const option = {
    tooltip: { trigger: 'item', formatter: (item: { name: string; value: number }) => `${item.name}<br/>${formatMoney(item.value)}` },
    series: [{
      type: 'pie',
      radius: ['69%', '87%'],
      center: ['50%', '50%'],
      avoidLabelOverlap: true,
      label: { show: false },
      itemStyle: { borderColor: '#ffffff', borderWidth: 4, borderRadius: 5 },
      data: categories.map((item) => ({ name: item.name, value: Number(item.amount_minor), itemStyle: { color: item.color } })),
    }],
  }

  return <div className="category-content">
    <div className="donut-wrap"><ReactEChartsCore echarts={echarts} option={option} style={{ height: 174, width: 174 }} /><div className="donut-center"><small>Total dépensé</small><strong>{formatMoney(total)}</strong></div></div>
    <div className="category-legend">{categories.map((item) => <div className="category-legend-row" key={`${item.name}-${item.color}`}><i style={{ background: item.color }} /><span>{item.name}</span><strong>{total ? Math.round(Number(item.amount_minor) / total * 100) : 0}%</strong></div>)}</div>
  </div>
}
