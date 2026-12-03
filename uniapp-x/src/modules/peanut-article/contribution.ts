export default {
  "moduleKey": "peanut.article",
  "pages": [
    {
      "path": "pages/news/news",
      "component": "./pages/news.uvue",
      "style": {
        "navigationBarTitleText": "资讯"
      }
    },
    {
      "path": "pages/news_detail/news_detail",
      "component": "./pages/detail.uvue",
      "style": {
        "navigationBarTitleText": "文章详情"
      }
    },
    {
      "path": "pages/search/search",
      "component": "./pages/news.uvue",
      "style": {
        "navigationBarTitleText": "搜索"
      }
    },
    {
      "path": "pages/collection/collection",
      "component": "./pages/collection.uvue",
      "style": {
        "navigationBarTitleText": "我的收藏"
      }
    }
  ],
  "slots": {
    "home": "./components/HomeContent.uvue"
  }
}
