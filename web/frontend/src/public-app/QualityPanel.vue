<script setup lang="ts">
import type { DirectoryQuality } from './api'
defineProps<{ quality: DirectoryQuality; detail?: boolean }>()
const labels = { disabled: '监控未开启', new: '等待首次巡检', stale: '巡检已过期', sparse: '覆盖不足',
  offline: '连续巡检失败', checking: '状态待确认', unstable: '可达率偏低', recent: '近期可用' }
const windows = ['day', 'week'] as const
</script>

<template>
  <div v-if="quality" class="quality">
    <div class="quality-title">
      <strong :class="quality.state">{{ labels[quality.state] }}</strong>
      <span>最后巡检 {{ quality.last_check_at || '暂无' }}</span>
    </div>
    <div class="metrics">
      <span>时段</span><span>可达率</span><span>有效样本</span><span>覆盖率</span>
      <template v-for="key in windows" :key="key">
        <b>{{ key === 'day' ? '24 小时' : '7 天' }}</b>
        <b>{{ quality[key].reachability == null ? '—' : quality[key].reachability + '%' }}</b>
        <b>{{ quality[key].samples }}</b>
        <b>{{ quality[key].coverage }}%</b>
      </template>
    </div>
    <p v-if="detail">平台从服务器侧巡检 TCP 端口，每 {{ quality.interval_minutes }} 分钟计一个时段。过去 24 小时覆盖
      {{ quality.day.covered }}/{{ quality.day.expected }} 个时段，7 天覆盖 {{ quality.week.covered }}/{{ quality.week.expected }} 个时段。
      可达率只计算有效检查，漏检只影响覆盖率。实际延迟和隧道可用性请在本地试连。</p>
  </div>
</template>

<style scoped>
.quality{background:var(--el-fill-color-lighter);border:1px solid var(--el-border-color-lighter);border-radius:9px;padding:12px;margin:12px 0;font-size:13px;color:var(--el-text-color-secondary)}
.quality-title{display:flex;justify-content:space-between;flex-wrap:wrap;gap:6px;align-items:center;font-size:12px}
strong{color:var(--el-color-warning-dark-2);font-size:13px}
.recent{color:var(--el-color-success-dark-2)}.offline{color:var(--el-color-danger)}
.metrics{display:grid;grid-template-columns:repeat(4,1fr);gap:7px 4px;margin-top:12px;text-align:right;font-variant-numeric:tabular-nums}
.metrics>*:nth-child(4n+1){text-align:left}
b{color:var(--el-text-color-primary);font-weight:550}
p{line-height:1.6;margin:12px 0 0}
</style>
