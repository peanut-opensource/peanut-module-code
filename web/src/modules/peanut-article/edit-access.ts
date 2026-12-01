import { hasMenuAction, hasPermission } from '@/hooks/permission';

import { useUserStore } from '@/store';

const editPermissions = [
  'peanut.article.list',
  'peanut.article.detail',
  'peanut.article.edit',
];

export function canUseArticleAction(action: string, permission = 'peanut.article.edit') {
  return hasMenuAction(`peanut.article.articles.${action}`, '/article/list', permission);
}

export default function canEditArticle(permissions: string[]): boolean {
  if (useUserStore().authorization_source === 'direct') {
    return (
      canUseArticleAction('edit') &&
      canUseArticleAction('detail', 'peanut.article.detail') &&
      canUseArticleAction('categories', 'peanut.article.category.all')
    );
  }
  return (
    canUseArticleAction('edit') &&
    editPermissions.every((permission) =>
      hasPermission(permission, undefined, permissions)
    )
  );
}
