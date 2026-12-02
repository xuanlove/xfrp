<script setup lang="ts">
// 统计卡片组件
import type { Component } from 'vue'

defineProps<{
  title: string
  value: number | string
  icon?: Component
  color?: string
  // 副标题/描述
  subtitle?: string
}>()
</script>

<template>
  <el-card shadow="hover" class="stat-card">
    <div class="stat-card__inner">
      <div
        class="stat-card__icon"
        :style="{ backgroundColor: color || 'var(--xfrp-primary)' }"
      >
        <el-icon :size="28" color="#fff">
          <component :is="icon" v-if="icon" />
        </el-icon>
      </div>
      <div class="stat-card__content">
        <div class="stat-card__title">{{ title }}</div>
        <div class="stat-card__value">{{ value }}</div>
        <div v-if="subtitle" class="stat-card__subtitle">{{ subtitle }}</div>
      </div>
    </div>
  </el-card>
</template>

<style scoped lang="scss">
.stat-card {
  &__inner {
    display: flex;
    align-items: center;
    gap: 16px;
  }
  &__icon {
    width: 56px;
    height: 56px;
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }
  &__content {
    flex: 1;
    min-width: 0;
  }
  &__title {
    font-size: 14px;
    color: #909399;
    margin-bottom: 4px;
  }
  &__value {
    font-size: 28px;
    font-weight: 600;
    color: #303133;
    line-height: 1.2;
  }
  &__subtitle {
    font-size: 12px;
    color: #c0c4cc;
    margin-top: 4px;
  }
}
</style>
