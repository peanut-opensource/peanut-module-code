<template>
  <UpgradePanel :readiness="state?.readiness || null" :tasks="state?.tasks || []" :busy="busy"
    :active="active" allowed :error="error" @refresh="load" @submit="submit" />
</template>
<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import axios from 'axios';
import { ElMessageBox } from 'element-plus';
import UpgradePanel from './UpgradePanel.vue';

import type { ModuleApiOperations } from './generated/openapi';
type Panel = ModuleApiOperations['getStandaloneUpgrade']['responses'][200]['content']['application/json']['data'];
const state = ref<Pick<Panel, 'tasks' | 'readiness'>>();
const busy = ref(false);
const error = ref('');
const active = computed(() => ['queued','running'].includes(state.value?.tasks[0]?.status || ''));
const path = '/adminapi/v1/ops/upgrade';
async function load() {
  busy.value = true;
  try {
    state.value = (await axios.get(path)).data;
    error.value = '';
  } catch { error.value = '读取升级建议失败'; }
  finally { busy.value = false; }
}
async function submit() {
  const target = state.value?.readiness?.target;
  if (!target || busy.value || active.value) return;
  await ElMessageBox.confirm('确认升级至 ' + target.release_key + '？共 ' + target.migrations + ' 条迁移。');
  busy.value = true;
  try {
    await axios.post(path, {}, {headers:{'Idempotency-Key':'platform-upgrade-'+target.sha256+'-'+crypto.randomUUID()}});
    await load();
  } catch { error.value = '提交失败，请刷新检查任务状态。'; }
  finally { busy.value = false; }
}
onMounted(load);
</script>
