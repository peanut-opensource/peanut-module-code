<template>
  <el-card>
    <template #header><div class="heading"><strong>应用升级</strong>
      <el-button :loading="busy" @click="$emit('refresh')">刷新建议</el-button></div></template>
    <el-alert v-if="error" :title="error" type="warning" :closable="false" />
    <p>当前版本　{{ readiness?.source.runtime.release_key || '暂无版本信息' }}</p>
    <template v-if="readiness?.target">
      <h3>可升级至 {{ readiness.target.release_key }}</h3>
      <p>{{ readiness.target.notes }}</p>
      <p>{{ readiness.target.migrations }} 条数据库迁移。{{ readiness.target.migrations ? '升级期间将短暂停止写入并备份数据库。' : '无需暂停服务。' }}</p>
      <el-button v-if="allowed" type="primary" :disabled="busy || active" @click="$emit('submit')">开始升级</el-button>
    </template>
    <p v-else-if="!busy">{{ readiness?.code === 'UPGRADE_CURRENT' ? '当前已是最新版本' : '暂时无法获取升级建议，请检查交付中心连接。' }}</p>
    <el-table :data="tasks" empty-text="暂无升级记录">
      <el-table-column prop="created_at" label="提交时间" />
      <el-table-column prop="target.release_key" label="目标版本" />
      <el-table-column label="进度"><template #default="{row}">{{ labels[row.status === 'running' ? row.current_step : row.status] || row.status }}</template></el-table-column>
      <el-table-column prop="last_error_code" label="失败原因" />
    </el-table>
  </el-card>
</template>
<script setup lang="ts">
defineProps<{
  readiness: { code: string; source: {runtime:{release_key: string | null}}; target: null | {
    release_key: string; notes: string; migrations: number; sha256: string;
  }} | null;
  tasks: {status: string}[]; busy: boolean; active: boolean; allowed: boolean; error?: string;
}>();
defineEmits(['refresh','submit']);
const labels: Record<string,string> = {queued:'等待领取',preflight:'核对建议',download:'下载整包',verify:'校验整包',
  deploy:'部署与健康检查',receipt:'回报结果',succeeded:'已完成',failed:'失败'};
</script>
<style scoped>.heading{display:flex;justify-content:space-between;align-items:center}p{margin:16px 0}.el-table{margin-top:24px}</style>
