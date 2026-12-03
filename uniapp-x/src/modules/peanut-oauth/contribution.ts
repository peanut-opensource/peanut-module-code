export default {
  moduleKey: 'peanut.oauth',
  pages: [
    { path: 'pages/oauth/complete', component: './pages/complete.uvue', style: { navigationBarTitleText: '完善资料' } },
    { path: 'pages/oauth/callback', component: './pages/callback.uvue', style: { navigationBarTitleText: '微信授权' } },
  ],
  slots: { 'oauth-login': './components/WechatAccount.uvue', 'oauth-binding': './components/WechatAccount.uvue' },
}
