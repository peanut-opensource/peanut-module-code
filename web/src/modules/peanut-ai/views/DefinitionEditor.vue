<script setup lang="ts">
  import { computed, reactive } from 'vue';
  import {
    capabilities,
    capabilityLabels,
    type Definition,
    type Entry,
  } from '../api';

  const props = defineProps<{
    authors: Entry[];
    definitions: Definition[];
    definition?: Definition;
    saving: boolean;
  }>();
  const emit = defineEmits<{
    close: [];
    save: [definition: Definition, author?: Entry];
  }>();
  const form = reactive<Definition>({
    key: '',
    name: '',
    enabled: true,
    author: '',
    ...props.definition,
    capabilities: [...(props.definition?.capabilities ?? [])],
  });
  const author = reactive<Entry>({ key: '', name: '', enabled: true });
  const newAuthor = '__new';
  const validKey = /^[a-z][a-z0-9_-]{0,63}$/;
  const valid = computed(
    () =>
      validKey.test(form.key) &&
      (props.definition ||
        !props.definitions.some((item) => item.key === form.key)) &&
      form.name &&
      form.capabilities.length &&
      (form.author === newAuthor
        ? validKey.test(author.key) &&
          author.name &&
          !props.authors.some((row) => row.key === author.key)
        : form.author)
  );
  function submit() {
    if (!valid.value) return;
    if (form.author === newAuthor) {
      emit('save', { ...form, author: author.key }, { ...author });
      return;
    }
    emit('save', { ...form });
  }
</script>

<template>
  <el-dialog
    :model-value="true"
    :title="definition ? '编辑目录模型' : '添加目录模型'"
    width="min(560px, calc(100vw - 24px))"
    class="pa-page-form-dialog"
    :close-on-click-modal="false"
    :show-close="!saving"
    :close-on-press-escape="!saving"
    @update:model-value="!$event && !saving && emit('close')"
  >
    <el-form label-position="top" :disabled="saving" @submit.prevent="submit">
      <el-form-item label="模型名称" required
        ><el-input v-model.trim="form.name" maxlength="120"
      /></el-form-item>
      <el-form-item label="模型标识" required>
        <el-input
          v-model.trim="form.key"
          :disabled="Boolean(definition)"
          maxlength="64"
          placeholder="小写字母开头，可含数字、连字符或下划线"
        />
      </el-form-item>
      <el-form-item label="模型厂商" required>
        <el-select v-model="form.author" filterable>
          <el-option
            v-for="item in authors"
            :key="item.key"
            :label="item.name"
            :value="item.key"
          />
          <el-option label="添加新厂商" :value="newAuthor" />
        </el-select>
      </el-form-item>
      <template v-if="form.author === newAuthor">
        <el-form-item label="厂商名称" required
          ><el-input v-model.trim="author.name" maxlength="120"
        /></el-form-item>
        <el-form-item label="厂商标识" required
          ><el-input
            v-model.trim="author.key"
            maxlength="64"
            placeholder="例如 openai"
        /></el-form-item>
      </template>
      <el-form-item label="支持的能力" required>
        <el-checkbox-group v-model="form.capabilities">
          <el-checkbox v-for="item in capabilities" :key="item" :value="item">{{
            capabilityLabels[item]
          }}</el-checkbox>
        </el-checkbox-group>
      </el-form-item>
      <el-form-item label="启用目录模型"
        ><el-switch v-model="form.enabled"
      /></el-form-item>
    </el-form>
    <template #footer>
      <el-button :disabled="saving" @click="emit('close')">取消</el-button>
      <el-button
        type="primary"
        :disabled="!valid"
        :loading="saving"
        @click="submit"
        >保存</el-button
      >
    </template>
  </el-dialog>
</template>
