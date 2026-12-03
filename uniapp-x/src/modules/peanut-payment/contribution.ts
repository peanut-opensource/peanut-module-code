export default {
  moduleKey: 'peanut.payment',
  pages: [
    { path: 'packages/pages/recharge/recharge', component: './pages/recharge.uvue', style: { navigationBarTitleText: '账户充值' } },
    { path: 'packages/pages/recharge_record/recharge_record', component: './pages/recharge-history.uvue', style: { navigationBarTitleText: '充值记录' } },
  ],
}
