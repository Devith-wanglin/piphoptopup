/**
 * The Khmer texts of the checkout, and those that the checkout and the admin panel share. The other texts of the
 * admin panel are in kmAdmin.js, because customers do not download that panel.
 *
 * Docs/UI-TEXT.md says which word to use for which thing. Write the whole path where a text is used, for example
 * `km.player.check`: km.test.js looks for these paths, and fails when a text is missing or no longer used.
 */
const km = {
  common: {
    loading: 'កំពុងផ្ទុក...',
    tryAgain: 'ព្យាយាមម្ដងទៀត',
  },

  copy: {
    copy: 'ចម្លង',
    copied: 'បានចម្លង',
    failed: 'ចម្លងមិនបានទេ។ សូមចុចសង្កត់លើលេខ ដើម្បីចម្លងដោយខ្លួនឯង។',
  },

  fields: {
    orderNumber: 'លេខបញ្ជាទិញ',
    game: 'ហ្គេម',
    package: 'កញ្ចប់',
    player: 'អ្នកលេង',
    amount: 'ចំនួនប្រាក់',
    reference: 'លេខយោង',
    userId: 'លេខ User ID',
    zoneId: 'លេខ Zone ID',
  },

  checkout: {
    tagline: 'បញ្ចូលពេជ្រ និងទិញកាតហ្គេមភ្លាមៗតាម Bakong KHQR • មិនបាច់មានគណនី',
    live: 'ទទួលបានភ្លាមៗ 24/7',
    stepsLabel: 'ជំហាននៃការទិញ',
    steps: ['អ្នកលេង', 'កញ្ចប់', 'បង់ប្រាក់'],
    stepDone: '(រួចហើយ)',
  },

  trust: {
    khqr: 'បង់ប្រាក់តាម Bakong KHQR',
    password: 'មិនដែលសុំពាក្យសម្ងាត់',
    instant: 'ទទួលបានភ្លាមៗលើអេក្រង់',
  },

  // How the customer gets what they bought. On the card of each game.
  games: {
    direct: 'តាម ID',
    code: 'កូដ USD',
  },

  player: {
    chooseGame: 'ជ្រើសរើសហ្គេម',
    loadingGames: 'កំពុងផ្ទុកហ្គេម...',
    region: 'តំបន់',
    userIdHint:
      'បើកប្រវត្តិរូប (Profile) ក្នុងហ្គេម ដើម្បីមើលលេខ ID។ អ្នកអាចចម្លងមកដាក់ទាំងអស់ ដូចជា 123456789 (1234)។',
    uid: 'លេខ Player ID (UID)',
    uidHint:
      'បើកប្រវត្តិរូប (Profile) ក្នុងហ្គេម ដើម្បីមើលលេខ UID។ Free Fire និង Free Fire MAX ប្រើលេខដូចគ្នា។',
    playerIdRule: 'សូមបំពេញលេខ ពី 6 ដល់ 15 ខ្ទង់។',
    zoneIdRule: 'សូមបំពេញលេខ ពី 2 ដល់ 5 ខ្ទង់។',
    check: 'ពិនិត្យឈ្មោះអ្នកលេង',
    checking: 'កំពុងពិនិត្យ...',
    found: 'រកឃើញហើយ។ តើឈ្មោះនេះត្រឹមត្រូវទេ?',
    regionOf: (region) => `តំបន់៖ ${region}`,
    confirm: 'ត្រឹមត្រូវ ជ្រើសរើសកញ្ចប់',
  },

  roblox: {
    howItWorks: 'របៀបទទួល',
    username: 'ឈ្មោះគណនី Roblox (Username)',
    usernameRule: 'សូមបំពេញឈ្មោះគណនី Roblox ពី 3 ដល់ 20 តួ។ ប្រើបានតែអក្សរអង់គ្លេស លេខ និងសញ្ញា _ មួយ។',
    codeHint: 'បង់ប្រាក់រួច លេខកូដកាតនឹងបង្ហាញនៅលើទំព័រនេះ។',
    passwordHint: 'យើងមិនដែលសុំពាក្យសម្ងាត់ Roblox របស់អ្នកទេ។',
    ageConfirm: 'ខ្ញុំមានអាយុ 16 ឆ្នាំឡើងទៅ ហើយយល់ព្រមតាម',
    terms: 'លក្ខខណ្ឌប្រើប្រាស់របស់ Roblox',
    ageRule: 'អ្នកទិញត្រូវមានអាយុ 16 ឆ្នាំឡើងទៅ ហើយយល់ព្រមតាមលក្ខខណ្ឌ។ បើត្រឹមត្រូវ សូមធីកប្រអប់នេះ។',
    chooseCard: 'ជ្រើសរើសកាត',
  },

  // Robux are sent to the account of the customer. A Roblox gift card is a code instead.
  robux: {
    direct: 'Robux ផ្ញើត្រង់ទៅគណនី Roblox របស់អ្នក',
    title: 'សូមអានមុនទិញ Robux',
    toAccount: (username) => `Robux នឹងផ្ញើទៅគណនី ${username}។ សូមពិនិត្យឈ្មោះនេះឱ្យច្បាស់ ព្រោះផ្ញើហើយ ដកវិញមិនបានទេ។`,
    gamepass:
      'Roblox អាចត្រូវការ Gamepass ដែលកំពុងដាក់លក់ក្នុងគណនីនេះ។ បើអ្នកមិនទាន់មាន សូមទាក់ទងមកយើងមុនបង់ប្រាក់។',
    pending: 'Roblox អាចដាក់ Robux ក្នុង Pending ពី 5 ទៅ 7 ថ្ងៃ មុនពេលអ្នកប្រើវាបាន។',
  },

  packages: {
    changePlayer: 'ប្ដូរអ្នកលេង',
    choose: 'ជ្រើសរើសកញ្ចប់',
    loading: 'កំពុងផ្ទុកកញ្ចប់...',
    none: 'ឥឡូវនេះមិនទាន់មានកញ្ចប់លក់ទេ។',
    delivery: 'ទទួលបានក្នុង',
    pay: (price) => `បង់ប្រាក់ ${price}`,
    creatingOrder: 'កំពុងបញ្ជាទិញ...',
  },

  payment: {
    scan: 'ស្កេន KHQR ដើម្បីបង់ប្រាក់',
    qr: 'KHQR សម្រាប់បង់ប្រាក់',
    timeLeft: 'នៅសល់ពេលបង់ប្រាក់',
    almostOver: (minutes) => `នៅសល់តិចជាង ${minutes} នាទីទៀតប៉ុណ្ណោះ។`,
    instructions: [
      'បើក App ធនាគាររបស់អ្នក រួចស្កេន KHQR នេះ។',
      'ពិនិត្យចំនួនប្រាក់ រួចបង់ប្រាក់។',
      'ត្រឡប់មកទំព័រនេះវិញ ហើយរង់ចាំ។',
    ],
    samePhone: 'បង់ប្រាក់តាមទូរស័ព្ទនេះមែនទេ? សូមថតអេក្រង់ រួចបើករូបនោះក្នុង App ធនាគារ។',
    copyText: 'ចម្លងអត្ថបទ KHQR',
    copyTextFailed: 'ចម្លងមិនបានទេ។ សូមថតអេក្រង់ KHQR ជំនួសវិញ។',
    waiting: 'កំពុងរង់ចាំការបង់ប្រាក់របស់អ្នក...',
    payOnce: 'សូមបង់ប្រាក់តែម្ដងគត់។ បង់រួច ទំព័រនេះនឹងប្ដូរដោយខ្លួនឯង ក្នុងរយៈពេលប្រហែល 1 នាទី។',
    wrongOrder: 'ជ្រើសរើសកញ្ចប់ ឬអ្នកលេងខុសមែនទេ?',
    timeOver: 'អស់ពេលបង់ប្រាក់ហើយ។ កំពុងពិនិត្យការបញ្ជាទិញ...',
    keepTrying: 'យើងនៅតែបន្តព្យាយាម។',
    dontPayAgain: 'បើអ្នកបានបង់ប្រាក់រួចហើយ សូមកុំបង់ប្រាក់ម្ដងទៀត។',
    checkAgain: 'ពិនិត្យម្ដងទៀត',
  },

  newOrder: {
    dontPayTwice: 'បើអ្នកបានបង់ប្រាក់រួចហើយ សូមរង់ចាំ ឬទាក់ទងមកយើង។ សូមកុំបង់ប្រាក់ពីរដង។',
    notPaid: 'ខ្ញុំមិនទាន់បានបង់ប្រាក់សម្រាប់ការបញ្ជាទិញនេះទេ។',
    create: 'បញ្ជាទិញថ្មី',
    buyAgain: 'ទិញម្ដងទៀត',
  },

  order: {
    summary: 'ព័ត៌មានការបញ្ជាទិញ',
    copyReceipt: 'ចម្លងបង្កាន់ដៃ',
    receiptLine: (label, value) => `${label}៖ ${value}`,
    checking: 'កំពុងពិនិត្យការបញ្ជាទិញ...',
    checkFailed: 'ពិនិត្យការបញ្ជាទិញមិនបានទេ',
    missing: 'រកមិនឃើញការបញ្ជាទិញនេះទេ',
    paid: 'បានទទួលប្រាក់ហើយ។ កំពុងផ្ញើជូនអ្នក...',
    paidText: 'ជាធម្មតាចំណាយពេលពីប៉ុន្មានវិនាទី ទៅ 3 នាទី។ សូមកុំបង់ប្រាក់ម្ដងទៀត។',
    delayed: 'ការផ្ញើយឺតជាងធម្មតា',
    delayedText: 'យើងបានទទួលប្រាក់របស់អ្នកហើយ។ សូមរង់ចាំ ឬទាក់ទងមកយើង។',
    completed: 'បញ្ចូលបានជោគជ័យ',
    completedText: (packageName, playerName) => `យើងបានផ្ញើ ${packageName} ទៅឱ្យ ${playerName} ហើយ។`,
    giftCardReady: 'កាតរបស់អ្នករួចរាល់ហើយ',
    review: 'យើងកំពុងពិនិត្យការបញ្ជាទិញរបស់អ្នក',
    reviewText: 'យើងបានទទួលប្រាក់របស់អ្នកហើយ។ បុគ្គលិករបស់យើងកំពុងពិនិត្យ សូមរង់ចាំ។',
    dontOrderAgain: 'សូមកុំបញ្ជាទិញថ្មី ហើយកុំបង់ប្រាក់ម្ដងទៀត។',
    expired: 'KHQR នេះផុតកំណត់ហើយ',
    expiredText: 'យើងមិនបានទទួលប្រាក់ទាន់ពេលទេ។ សូមកុំប្រើ KHQR នេះទៀត។',
    lateCheck: 'យើងនៅតែបន្តពិនិត្យ ក្រែងអ្នកបានបង់ប្រាក់យឺត។',
    failed: 'ការបញ្ជាទិញនេះមិនជោគជ័យទេ',
    failedText: 'សូមទាក់ទងមកយើង។',
  },

  giftCard: {
    code: (usd) => `លេខកូដកាត Roblox តម្លៃ $${usd}`,
    copy: 'ចម្លងលេខកូដ',
    redeem: 'ចូលគណនី Roblox រួចបំពេញលេខកូដនេះនៅ',
    secret: 'សូមកុំបង្ហាញលេខកូដនេះដល់អ្នកណា ព្រោះអ្នកណាមានលេខកូដ អាចយកវាទៅប្រើបាន។',
    saved: 'ខ្ញុំបានរក្សាទុកលេខកូដរួចហើយ។ ទំព័រនេះនឹងមិនបង្ហាញវាម្ដងទៀតទេ។',
  },

  support: {
    needHelp: 'ត្រូវការជំនួយមែនទេ?',
    contact: 'ទាក់ទងមកយើង',
    sendNumber: 'សូមទាក់ទងមកយើង ហើយផ្ញើលេខបញ្ជាទិញខាងលើ។',
  },

  // By `error.code` (API-CONTRACT.md, Section 1). SERVER_ERROR also stands for every code that is not in this list.
  errors: {
    VALIDATION_FAILED: 'ព័ត៌មានខ្លះមិនត្រឹមត្រូវទេ។ សូមពិនិត្យ រួចព្យាយាមម្ដងទៀត។',
    INVALID_PLAYER: 'រកមិនឃើញអ្នកលេងនេះទេ។ សូមពិនិត្យហ្គេម និងលេខ ID ឬឈ្មោះគណនី ម្ដងទៀត។',
    ACCOUNT_NOT_ELIGIBLE: 'គណនីហ្គេមនេះទិញកញ្ចប់នេះមិនបានទេ។ សូមជ្រើសរើសកញ្ចប់ផ្សេង។',
    LOOKUP_UNAVAILABLE: 'ឥឡូវនេះពិនិត្យឈ្មោះអ្នកលេងមិនបានទេ។ សូមរង់ចាំប៉ុន្មាននាទី រួចព្យាយាមម្ដងទៀត។',
    GAME_NOT_FOUND: 'ឥឡូវនេះមិនទាន់មានលក់សម្រាប់ហ្គេមនេះទេ។',
    PACKAGE_NOT_FOUND: 'កញ្ចប់នេះឈប់លក់ហើយ។ សូមជ្រើសរើសកញ្ចប់ផ្សេង។',
    PAYMENT_UNAVAILABLE:
      'ឥឡូវនេះបង់ប្រាក់មិនបានទេ។ ប្រាក់របស់អ្នកមិនត្រូវបានកាត់ទេ។ សូមរង់ចាំប៉ុន្មាននាទី រួចព្យាយាមម្ដងទៀត។',
    PIN_OUT_OF_STOCK: 'កាតនេះអស់ពីស្តុកហើយ។ សូមជ្រើសរើសកាតផ្សេង ឬព្យាយាមម្ដងទៀតពេលក្រោយ។',
    DELIVERY_UNAVAILABLE:
      'ឥឡូវនេះយើងផ្ញើកញ្ចប់នេះមិនបានទេ។ ប្រាក់របស់អ្នកមិនត្រូវបានកាត់ទេ។ សូមព្យាយាមម្ដងទៀតពេលក្រោយ។',
    ORDER_NOT_FOUND: 'រកមិនឃើញការបញ្ជាទិញនេះទេ។',
    ORDER_ALREADY_PAID: 'ការបញ្ជាទិញនេះបានបង់ប្រាក់រួចហើយ។ សូមកុំបង់ប្រាក់ម្ដងទៀត។',
    ORDER_EXPIRED: 'KHQR នេះផុតកំណត់ហើយ។ សូមកុំប្រើវាទៀត។',
    UNAUTHENTICATED: 'អ៊ីមែល ឬពាក្យសម្ងាត់មិនត្រឹមត្រូវទេ។',
    FORBIDDEN: 'គណនីនេះគ្មានសិទ្ធិចូលផ្នែកគ្រប់គ្រងទេ។',
    RATE_LIMITED: 'មានការព្យាយាមច្រើនដងពេក។ សូមរង់ចាំ 1 នាទី រួចព្យាយាមម្ដងទៀត។',
    NETWORK_ERROR: 'ភ្ជាប់មិនបានទេ។ សូមពិនិត្យអ៊ីនធឺណិតរបស់អ្នក។',
    SERVER_ERROR: 'ប្រព័ន្ធមានបញ្ហា។ សូមព្យាយាមម្ដងទៀត។',
  },

  // The country codes of the Free Fire lookup.
  regions: {
    KH: 'កម្ពុជា',
    SG: 'សិង្ហបុរី',
    MY: 'ម៉ាឡេស៊ី',
    PH: 'ហ្វីលីពីន',
  },

  // Names and notes that the server sends in English (GameSeeder, PackageSeeder, TopixPackageSeeder, PackageService).
  // A text that is not in this list, for example a package name that an admin typed, is shown as it is.
  serverTexts: [
    [/^(\d+) Diamonds$/, 'ពេជ្រ $1 គ្រាប់'],
    [/^\$(\d+) Gift Card$/, 'កាត Roblox $$$1'],
    [/^(\d+)-(\d+) seconds$/, '$1-$2 វិនាទី'],
    [/^(\d+)-(\d+) minutes$/, '$1-$2 នាទី'],
    [/^Up to (\d+) days$/, 'យ៉ាងយូរ $1 ថ្ងៃ'],
    [/^First top-up bonus$/, 'បន្ថែមពេជ្រ ពេលបញ្ចូលលើកដំបូង'],
    [/^1x per account$/, 'ទិញបានម្ដងគត់ក្នុងមួយគណនី'],
    [/^Max stack (\d+) weeks$/, 'ទិញបន្តគ្នាបានយ៉ាងច្រើន $1 សប្ដាហ៍'],
    [/^Global \/ Cambodia$/, 'គណនី Global និងកម្ពុជា'],
    [/^Supports KH \/ SG \/ MY \/ PH accounts$/, 'គណនីកម្ពុជា សិង្ហបុរី ម៉ាឡេស៊ី និងហ្វីលីពីន'],
    [
      /^Gift card code in USD\. You redeem it yourself at roblox\.com\/redeem$/,
      'កាតជាប្រាក់ដុល្លារ (USD)។ អ្នកបំពេញលេខកូដដោយខ្លួនឯងនៅ roblox.com/redeem',
    ],
  ],
};

export default km;
