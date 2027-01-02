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
    close: 'បិទ',
    understood: 'យល់ហើយ',
    pages: 'ទំព័រ',
    previousPage: 'មុន',
    nextPage: 'បន្ទាប់',
    pageOf: (page, lastPage) => `ទំព័រទី ${page} នៃ ${lastPage}`,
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
    code: 'លេខកូដ',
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
    product: 'ជ្រើសរើសអ្វីដែលអ្នកចង់ទិញ',
    giftCardBadge: '1–3 នាទី • គ្មានជាប់ Pending',
    giftCardText: 'លេខកូដសម្រាប់បំពេញដោយខ្លួនឯងនៅ roblox.com/redeem។ បំពេញរួច ប្រើ Robux បានភ្លាមៗ។',
    howItWorks: 'របៀបទទួល',
    username: 'ឈ្មោះគណនី Roblox (Username)',
    usernameRule: 'សូមបំពេញឈ្មោះគណនី Roblox ពី 3 ដល់ 20 តួ។ ប្រើបានតែអក្សរអង់គ្លេស លេខ និងសញ្ញា _ មួយ។',
    codeHint: 'បង់ប្រាក់រួច លេខកូដកាតនឹងបង្ហាញនៅលើទំព័រនេះ។',
    passwordHint: 'យើងមិនដែលសុំពាក្យសម្ងាត់ Roblox របស់អ្នកទេ។',
    ageConfirm: (age) => `ខ្ញុំមានអាយុ ${age} ឆ្នាំឡើងទៅ ហើយយល់ព្រមតាម`,
    terms: 'លក្ខខណ្ឌប្រើប្រាស់របស់ Roblox',
    ageRule: (age) =>
      `អ្នកទិញត្រូវមានអាយុ ${age} ឆ្នាំឡើងទៅ ហើយយល់ព្រមតាមលក្ខខណ្ឌ។ បើត្រឹមត្រូវ សូមធីកប្រអប់នេះ។`,
    chooseCard: 'ជ្រើសរើសកាត',
  },

  // Robux are sent to the account of the customer. A Roblox gift card is a code instead.
  // Limblox Instant Transfer: the Robux arrive in seconds, ready to spend, after Roblox's one-time age check.
  robux: {
    badge: 'បញ្ជូនផ្ទាល់ 5–60 វិនាទី • ចូលគណនីភ្លាមៗ',
    direct: 'Robux ផ្ញើត្រង់ទៅគណនី Roblox របស់អ្នក ហើយចូលគណនីភ្លាមៗ។',
    inStock: 'មានស្តុក — ផ្ញើ Robux រហ័ស (Robux Send)',
    outOfStock: 'អស់ស្តុកបណ្តោះអាសន្ន',
    joinGroup: 'ចូល Group ដើម្បីដឹងពេលមានស្តុកវិញ',
    title: 'សូមអានមុនទិញ Robux',
    toAccount: (username) => `Robux នឹងផ្ញើទៅគណនី ${username}។ សូមពិនិត្យឈ្មោះនេះឱ្យច្បាស់ ព្រោះផ្ញើហើយ ដកវិញមិនបានទេ។`,
    ageCheck: 'គណនីនេះត្រូវបានធ្វើ age check រួចហើយនៅក្នុង Roblox។ បើមិនទាន់ធ្វើ គណនីនេះទទួល Robux មិនបានទេ។',
    twoStep:
      'Roblox កំណត់ចំនួន Robux ដែលគណនីមួយអាចទទួលបាន។ បើគណនីបើក 2-Step Verification គណនីអាចទទួលបានរហូតដល់ 5,000 Robux ក្នុងមួយថ្ងៃ និង 10,000 Robux ក្នុងមួយខែ។ បើមិនបើក គណនីទទួលបានត្រឹម 500 Robux ក្នុងមួយថ្ងៃ និង 1,000 Robux ក្នុងមួយខែ។ សូមបើកវានៅ Settings រួចចុច Security។',
    check: 'មុនពេលបង់ប្រាក់ យើងពិនិត្យជាមួយ Roblox ថាគណនីនេះអាចទទួល Robux ចំនួននេះបានឬអត់។',
    pending: 'Robux ចូលគណនីរបស់អ្នកក្នុងរយៈពេល 5 ទៅ 60 វិនាទី ហើយអ្នកប្រើវាបានភ្លាម។',
    directMinutes: 'Robux ផ្ញើត្រង់ទៅគណនី Roblox របស់អ្នក ក្នុងប៉ុន្មាននាទី។',
    pendingMinutes: 'Robux ចូលគណនីរបស់អ្នកក្នុងប៉ុន្មាននាទី។',
  },

  // The three ways in which Robux reach an account, by the name of the route in the API. `wait` is also shown before the
  // payment and after the delivery.
  robuxRoutes: {
    choose: 'ជ្រើសរើសវិធីទទួល Robux',
    badge: 'សូមជ្រើសរើសវិធីទទួលខាងក្រោម',
    text: 'Robux ផ្ញើទៅគណនី Roblox របស់អ្នក។ រយៈពេលរង់ចាំ អាស្រ័យលើវិធីដែលអ្នកជ្រើសរើស។',
    available: (robux) => `នៅសល់ ${robux} Robux`,
    maxPerOrder: (robux) => `ទិញបានដល់ ${robux} Robux ក្នុងមួយការបញ្ជាទិញ`,
    howItWorks: (name) => `របៀបទទួលតាម ${name}`,
    instant_transfer: {
      time: 'ទទួលបានភ្លាមៗ 5–60 វិនាទី',
      slowerTime: 'ទទួលបានក្នុងប៉ុន្មាននាទី',
      rule: 'សម្រាប់អ្នកអាយុ 18 ឆ្នាំឡើងទៅ ដែលគណនីបានពិនិត្យអាយុក្នុង Roblox រួចហើយ។',
    },
    group_payout: {
      time: 'ត្រូវនៅក្នុង Group • ទទួលបានក្នុងប៉ុន្មាននាទី',
      rule: 'អ្នកចូល Group ថ្មី ត្រូវរង់ចាំ 3 ទៅ 14 ថ្ងៃ មុនទិញបាន។ ទិញបានចាប់ពី 100 Robux។',
      steps: [
        'បំពេញ Username ខាងក្រោម។ យើងពិនិត្យថា Group អាចផ្ញើ Robux ទៅគណនីរបស់អ្នកបានឬនៅ។',
        'បើមិនទាន់បាន សូមចូល Group ដែលយើងបង្ហាញ ហើយត្រឡប់មកវិញតាមថ្ងៃកំណត់។ អ្នកមិនទាន់បង់ប្រាក់ទេ។',
        'បើបានហើយ សូមជ្រើសរើសកញ្ចប់ រួចបង់ប្រាក់។ Robux ផ្ញើទៅអ្នកក្នុងប៉ុន្មាននាទី។',
      ],
      wait: 'ក្រោយផ្ញើរួច Roblox អាចបង្ហាញ Robux ជា Pending រហូតដល់ 10 ថ្ងៃ មុនអ្នកប្រើបាន។',
      sending: 'Group កំពុងផ្ញើ Robux ទៅគណនីរបស់អ្នក។ ជាធម្មតាចំណាយពេលប៉ុន្មាននាទី។ សូមកុំចេញពី Group។',
    },
    gamepass: {
      time: 'មិនបាច់ចូល Group • រង់ចាំ 5–7 ថ្ងៃ',
      rule: 'អ្នកបង្កើត Gamepass ក្នុង Roblox ហើយយើងទិញវា។ ទិញបានចាប់ពី 25 Robux។',
      steps: [
        'បំពេញ Username ខាងក្រោម រួចជ្រើសរើសកញ្ចប់។',
        'បង្កើត Gamepass ក្នុងគណនីរបស់អ្នក តាមតម្លៃដែលយើងបង្ហាញ រួចដាក់ link របស់វា។',
        'បង់ប្រាក់។ បន្ទាប់មក យើងទិញ Gamepass របស់អ្នកដោយស្វ័យប្រវត្តិ។',
      ],
      wait: 'ក្រោយយើងទិញរួច Roblox បង្ហាញ Robux ជា Pending 5 ទៅ 7 ថ្ងៃ មុនអ្នកប្រើបាន។',
      sending: 'យើងកំពុងទិញ Gamepass របស់អ្នក។ ជាធម្មតាចំណាយពេលប៉ុន្មាននាទី។',
    },
  },

  // Whether a group can send Robux to the account of the customer.
  robuxGroup: {
    checking: 'កំពុងពិនិត្យ Group របស់អ្នក...',
    canReceive: 'Group អាចផ្ញើ Robux ទៅគណនីនេះបានឥឡូវនេះ',
    notYet: 'Group មិនទាន់អាចផ្ញើ Robux ទៅគណនីនេះបានទេ',
    stillWaiting: 'គណនីនេះចូល Group ហើយ តែមិនទាន់គ្រប់ថ្ងៃកំណត់ទេ',
    ready: (name, date) => `${name}៖ ទិញបានចាប់ពី ${date}`,
    join: 'សូមចូល Group ខាងក្រោមក្នុង Roblox។ ចូលច្រើនប្រសើរជាង ព្រោះ Group មួយអាចអស់ Robux។ សូមកុំចេញពី Group ព្រោះថ្ងៃកំណត់នឹងរាប់សារជាថ្មី។',
    comeBack: (days, date) => `រង់ចាំ ${days} ថ្ងៃ។ បើចូលថ្ងៃនេះ ទិញបានចាប់ពី ${date}`,
    open: 'ចូល Group',
    dontPay: 'អ្នកមិនទាន់បង់ប្រាក់ទេ។ បើមិនចង់រង់ចាំ សូមជ្រើសរើសវិធីផ្សេង។',
    needed: 'គណនីរបស់អ្នកត្រូវនៅក្នុង Group គ្រប់ថ្ងៃកំណត់ជាមុនសិន។',
  },

  // The gamepass that we buy from the customer. The English words are those of the Creator Dashboard of Roblox.
  gamepass: {
    title: 'បង្កើត Gamepass សម្រាប់កញ្ចប់នេះ',
    price: 'តម្លៃដែលត្រូវដាក់លើ Gamepass',
    copyPrice: 'ចម្លងតម្លៃ',
    copyFailed: 'ចម្លងមិនបានទេ។ សូមបំពេញលេខនេះដោយខ្លួនឯង។',
    why: (robux) => `Roblox កាត់ 30% ពីតម្លៃ Gamepass។ តាមតម្លៃនេះ អ្នកទទួលបាន ${robux} Robux គត់។`,
    steps: (price) => [
      'បើក Creator Dashboard រួចជ្រើសរើស Experience មួយរបស់អ្នក។ បើមិនទាន់មាន សូមបង្កើតមួយ។',
      'ចុច Passes រួចបង្កើត Pass ថ្មី។',
      `ក្នុង Sales សូមបើក On Sale បិទ Managed Pricing ដាក់តម្លៃ ${price} រួចរក្សាទុក។`,
      'ចម្លង link របស់ Gamepass មកដាក់ខាងក្រោម។',
    ],
    openDashboard: 'បើក Creator Dashboard',
    link: 'Link ឬលេខរបស់ Gamepass',
    linkHint: 'Gamepass ត្រូវជារបស់គណនីដែលអ្នកបានពិនិត្យ។ យើងពិនិត្យវាជាមួយ Roblox មុនអ្នកបង់ប្រាក់។',
    linkRule: 'សូមដាក់ link របស់ Gamepass ដូចជា https://www.roblox.com/game-pass/123456789 ឬលេខរបស់វា។',
    keep: (price) => `សូមកុំប្ដូរ ឬលុប Gamepass របស់អ្នក។ វាត្រូវដាក់លក់ក្នុងតម្លៃ ${price} Robux រហូតដល់យើងទិញវា។`,
  },

  // Which Roblox accounts can get Robux, and how customers check their own.
  robloxAccount: {
    checkBeforeBuying: 'ពិនិត្យគណនី Roblox របស់អ្នកជាមុន',
    noRefund: 'បើផ្ញើជោគជ័យរួចហើយ មិនអាចសងលុយវិញបានទេ!',
    cannotBuy: 'ធ្វើមិនបាន',
    canBuy: 'ទិញបាន (18+)',
    readMore: 'អានបន្ថែម',
    rules: [
      'មានតែអ្នកអាយុ 18 ឆ្នាំឡើងទៅ ដែលមានគណនី ROBLOX ធម្មតា និងបានពិនិត្យអាយុរួចហើយ ទើបទទួល Robux Send បាន។',
      'ROBLOX KIDS និង ROBLOX SELECT ជាគណនីសម្រាប់ក្មេង។ គណនីទាំងពីរនេះទទួល Robux Send មិនបានទេ។',
      'Unchecked គឺជាគណនីដែលមិនទាន់បានពិនិត្យអាយុក្នុង Roblox។ សូមពិនិត្យអាយុជាមុនសិន។',
      'បើអ្នកបំពេញឈ្មោះ ឬ ID ខុស ឬប្រើគណនីដែលទទួលមិនបាន យើងមិនអាចសងលុយវិញបានទេ បើផ្ញើជោគជ័យរួចហើយ។',
    ],
    checkMine: 'ឆែកគណនីខ្ញុំ — AGE + LIMIT',
    enterUsername: 'វាយ Username ហើយយើងពិនិត្យឈ្មោះ និងរូបភាពឲ្យភ្លាម',
    check: 'ពិនិត្យ',
    checkFirst: 'សូមពិនិត្យ Username របស់អ្នកជាមុនសិន។',
    seeExample: 'មើលរូបស្អាត',
    whereIsUsername: 'រកឈ្មោះនៅឯណា?',
    valid: 'គណនីត្រឹមត្រូវ — អាចទិញ Robux Send បាន',
    // For the routes that need no age check.
    found: 'រកឃើញគណនីនេះហើយ។ សូមពិនិត្យឈ្មោះ និងរូបភាព',
    kindUnknown:
      'Roblox មិនប្រាប់យើងថាគណនីនេះជា KIDS, SELECT, Unchecked ឬជារបស់អ្នកអាយុក្រោម 18 ឆ្នាំទេ។ សូមមើលដោយខ្លួនឯងឱ្យច្បាស់ មុនបង់ប្រាក់។',
    age: 'អាយុគណនី',
    years: (count) => `${count} ឆ្នាំ`,
    days: (count) => `${count} ថ្ងៃ`,
    use: 'ប្រើគណនីនេះ',

    lookYourself: 'មើលដោយខ្លួនឯងក្នុង Roblox',
    settingsSteps: [
      'ចូល Settings (រូបកង់ធ្មេញ)។ ក្នុងទូរស័ព្ទ សូមចុច More (•••) ជាមុនសិន។',
      'ចុច Account Info ហើយមើលអាយុរបស់អ្នក។ អ្នកត្រូវមានអាយុ 18 ឆ្នាំឡើងទៅ ហើយគណនីបានពិនិត្យអាយុរួច។',
      'ចុច Security ហើយបើក 2-Step Verification។',
    ],
    limits:
      'បើមិនបើក 2-Step Verification គណនីមួយទទួលបានត្រឹម 500 Robux ក្នុងមួយថ្ងៃ និង 1000 Robux ក្នុងមួយខែ។ បើបើករួច ទទួលបានត្រឹម 5000 Robux ក្នុងមួយថ្ងៃ និង 10000 Robux ក្នុងមួយខែ។',

    exampleTitle: 'Profile Roblox ដែលត្រឹមត្រូវ',
    exampleSigns: [
      'ឃើញរូបតួអង្គ និងឈ្មោះច្បាស់',
      'មាន @username នៅក្រោមឈ្មោះ',
      'គ្មានពាក្យ KIDS ឬ SELECT នៅជាប់ពាក្យ ROBLOX',
    ],
    drawing: 'រូបគំនូរ Profile របស់ CoolKid។ នៅក្រោមឈ្មោះ CoolKid មាន @CoolKid123។',
    drawingHint: 'នេះជារូបគំនូរ។ App Roblox របស់អ្នកអាចខុសពីនេះបន្តិច។',
    notThisName: 'មិនមែនឈ្មោះនេះទេ',
    thisName: 'ចម្លងឈ្មោះនេះ',
    findSteps: [
      'បើក App Roblox ឬ roblox.com រួចចូល Profile របស់អ្នក។',
      'មើលឈ្មោះដែលមានសញ្ញា @ នៅខាងមុខ។ វានៅក្រោមឈ្មោះធំ (Display Name)។',
      'ចុចសង្កត់លើឈ្មោះនោះដើម្បីចម្លង រួចយកមកដាក់ទីនេះ។ បើចម្លងមិនបាន សូមវាយឱ្យដូចគ្នា។',
    ],
    findInSettings: 'រកមិនឃើញមែនទេ? សូមចូល Settings រួចចុច Account Info ដើម្បីមើល Username។',
  },

  // By `status` of GET /stock/roblox. The admin panel shows them too.
  liveStock: {
    in_stock: 'មានស្តុក',
    low_stock: 'ស្តុកនៅសល់តិច',
    out_of_stock: 'អស់ស្តុកបណ្តោះអាសន្ន',
  },

  packages: {
    changePlayer: 'ប្ដូរអ្នកលេង',
    choose: 'ជ្រើសរើសកញ្ចប់',
    loading: 'កំពុងផ្ទុកកញ្ចប់...',
    none: 'ឥឡូវនេះមិនទាន់មានកញ្ចប់លក់ទេ។',
    delivery: 'ទទួលបានក្នុង',
    total: (usd, khr) => `សរុប: $${usd} (${khr})`,
    pay: 'បន្តទៅបង់ប្រាក់',
    creatingOrder: 'កំពុងបញ្ជាទិញ...',
  },

  // Chosen by the owner word for word, also ទូទាត់ (Docs/UI-TEXT.md).
  paymentMethod: {
    title: '៣. ជ្រើសរើសវិធីបង់ប្រាក់ (Payment Method)',
    aba_khqr: 'ស្កេនទូទាត់ជាមួយកម្មវិធី ABA Mobile / Scan to pay with ABA app',
    bakong_khqr: 'ស្កេនទូទាត់ជាមួយគ្រប់កម្មវិធីធនាគារ / Scan to pay with any banking app',
  },

  // Instead of the same texts in `payment`, when the customer has chosen ABA Pay.
  abaPay: {
    scan: 'ស្កេនជាមួយ ABA Mobile ដើម្បីបង់ប្រាក់',
    openApp: 'បើកក្នុង ABA Mobile',
    otherPhone: 'បើក ABA Mobile លើទូរស័ព្ទនោះ រួចស្កេន KHQR នេះ។',
    samePhone: [
      'ចុច «រក្សាទុករូប KHQR» ឬថតអេក្រង់។',
      'បើក ABA Mobile រួចជ្រើសរើសរូបនោះ នៅកន្លែងស្កេន។',
      'ពិនិត្យចំនួនប្រាក់ រួចបង់ប្រាក់ ហើយត្រឡប់មកទំព័រនេះវិញ។',
    ],
    // Instead of `samePhone`, when there is a button with the text of `openApp`.
    samePhoneWithApp: [
      'ចុចប៊ូតុង «បើកក្នុង ABA Mobile»។',
      'ពិនិត្យចំនួនប្រាក់ រួចបង់ប្រាក់ ហើយត្រឡប់មកទំព័រនេះវិញ។',
    ],
  },

  payment: {
    scan: 'ស្កេន KHQR ដើម្បីបង់ប្រាក់',
    qr: 'KHQR សម្រាប់បង់ប្រាក់',
    timeLeft: 'នៅសល់ពេលបង់ប្រាក់',
    almostOver: (minutes) => `នៅសល់តិចជាង ${minutes} នាទីទៀតប៉ុណ្ណោះ។`,
    // The steps name the button with the text of `saveImage`.
    saveImage: 'រក្សាទុករូប KHQR',
    imageSaved: 'សូមរកមើលរូប KHQR ក្នុងទូរស័ព្ទរបស់អ្នក។ បើរកមិនឃើញ សូមថតអេក្រង់ជំនួសវិញ។',
    imageFailed: 'រក្សាទុករូបមិនបានទេ។ សូមថតអេក្រង់ KHQR ជំនួសវិញ។',
    onThisPhone: 'បង់ប្រាក់តាមទូរស័ព្ទនេះ',
    samePhone: [
      'ចុច «រក្សាទុករូប KHQR» ឬថតអេក្រង់។',
      'បើក App ធនាគាររបស់អ្នក រួចជ្រើសរើសរូបនោះ នៅកន្លែងស្កេន។',
      'ពិនិត្យចំនួនប្រាក់ រួចបង់ប្រាក់ ហើយត្រឡប់មកទំព័រនេះវិញ។',
    ],
    onOtherPhone: 'បង់ប្រាក់តាមទូរស័ព្ទផ្សេង',
    otherPhone: 'បើក App ធនាគារលើទូរស័ព្ទនោះ រួចស្កេន KHQR នេះ។',
    copyText: 'ចម្លងអត្ថបទ KHQR',
    copyTextFailed: 'ចម្លងមិនបានទេ។ សូមថតអេក្រង់ KHQR ជំនួសវិញ។',
    waiting: 'កំពុងរង់ចាំការបង់ប្រាក់របស់អ្នក...',
    payOnce: 'សូមបង់ប្រាក់តែម្ដងគត់។ បង់រួច ទំព័រនេះនឹងប្ដូរដោយខ្លួនឯង ក្នុងរយៈពេលប៉ុន្មានវិនាទី។',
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
    // For an expired KHQR: the same player and package again, or another one.
    renew: 'យក KHQR ថ្មី',
    change: 'ប្ដូរអ្នកលេង ឬកញ្ចប់',
    // After a payment for an order that we could not deliver.
    needsNewPayment: 'ការបញ្ជាទិញថ្មី ត្រូវបង់ប្រាក់ថ្មី។',
    numberSaved: 'ខ្ញុំបានរក្សាទុក ឬផ្ញើលេខបញ្ជាទិញនេះរួចហើយ។',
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
    paidText: 'ជាធម្មតាចំណាយពេលពី 30 វិនាទី ទៅ 2 នាទី។ សូមកុំបង់ប្រាក់ម្ដងទៀត។',
    progress: 'ជំហាននៃការផ្ញើ',
    received: 'បានទទួលប្រាក់',
    sendingTo: (playerName) => `កំពុងផ្ញើទៅ ${playerName}`,
    preparingCode: 'កំពុងរៀបចំលេខកូដ',
    willReceive: (packageName) => `អ្នកទទួលបាន ${packageName}`,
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
    // `support.refundPolicy` comes right after it.
    failedText: 'យើងបានទទួលប្រាក់របស់អ្នកហើយ តែផ្ញើជូនមិនបានទេ។',
  },

  giftCard: {
    code: (packageName) => `លេខកូដ៖ ${packageName}`,
    copy: 'ចម្លងលេខកូដ',
    redeem: 'ចូលគណនី Roblox រួចបំពេញលេខកូដនេះនៅ',
    secret: 'សូមកុំបង្ហាញលេខកូដនេះដល់អ្នកណា ព្រោះអ្នកណាមានលេខកូដ អាចយកវាទៅប្រើបាន។',
    saved: 'ខ្ញុំបានរក្សាទុកលេខកូដរួចហើយ។ ទំព័រនេះនឹងមិនបង្ហាញវាម្ដងទៀតទេ។',
    notHere: 'លេខកូដមិនមាននៅលើទំព័រនេះទេ។ បើអ្នកមិនទាន់បានទទួលវា សូមទាក់ទងមកយើង។',
  },

  account: {
    login: 'ចូលគណនី',
    loggingIn: 'កំពុងចូល...',
    register: 'បង្កើតគណនី',
    registering: 'កំពុងបង្កើត...',
    logOut: 'ចាកចេញ',
    noAccount: 'មិនទាន់មានគណនីមែនទេ?',
    hasAccount: 'មានគណនីរួចហើយមែនទេ?',
    optional: 'ទីនេះបង្ហាញតែការបញ្ជាទិញដែលអ្នកធ្វើ ក្រោយពេលចូលគណនី។ អ្នកក៏អាចទិញបាន ដោយមិនបាច់មានគណនីដែរ។',
    name: 'ឈ្មោះ',
    nameRule: 'សូមបំពេញឈ្មោះរបស់អ្នក។',
    email: 'អ៊ីមែល',
    emailRule: 'សូមបំពេញអ៊ីមែលឱ្យត្រឹមត្រូវ ដូចជា sok@example.com។',
    emailTaken: 'អ៊ីមែលនេះមានគណនីរួចហើយ។ សូមចូលគណនី ឬប្រើអ៊ីមែលផ្សេង។',
    password: 'ពាក្យសម្ងាត់',
    passwordMissing: 'សូមបំពេញពាក្យសម្ងាត់។',
    passwordRule: 'សូមបំពេញពាក្យសម្ងាត់ ពី 8 ដល់ 72 តួ។ បើប្រើអក្សរខ្មែរ សូមកុំឱ្យលើស 24 តួ។',
    passwordAgain: 'បំពេញពាក្យសម្ងាត់ម្ដងទៀត',
    passwordMismatch: 'ពាក្យសម្ងាត់ទាំងពីរមិនដូចគ្នាទេ។',
  },

  myOrders: {
    title: 'ប្រវត្តិបញ្ជាទិញ',
    backToShop: 'ត្រឡប់ទៅហាង',
    none: 'មិនទាន់មានការបញ្ជាទិញក្នុងគណនីនេះទេ។',
    time: 'ម៉ោងកម្ពុជា',
    status: {
      pending_payment: 'រង់ចាំបង់ប្រាក់',
      paid: 'បានទទួលប្រាក់',
      processing: 'កំពុងផ្ញើ',
      completed: 'ជោគជ័យ',
      manual_review: 'កំពុងពិនិត្យ',
      failed: 'មិនជោគជ័យ',
    },
  },

  support: {
    needHelp: 'ត្រូវការជំនួយមែនទេ?',
    contact: 'ទាក់ទងមកយើង',
    sendNumber: 'សូមទាក់ទងមកយើង ហើយផ្ញើលេខបញ្ជាទិញខាងលើ។',
    // Chosen by the owner word for word, also the Khmer digits. It names the account of `VITE_SUPPORT_URL`.
    refundPolicy:
      'ប្រសិនបើការបញ្ជាទិញរបស់អ្នកបរាជ័យ (Failed) បន្ទាប់ពីបានស្កេនបង់ប្រាក់រួចរាល់ សូមទាក់ទងមកកាន់ Telegram @devith_virgo ដោយភ្ជាប់មកជាមួយលេខសម្គាល់ការបញ្ជាទិញ (Order ID) និងរូបភាព KHQR (Bakong ឬ ABA) របស់អ្នក។ ក្រុមការងារនឹងផ្ទៀងផ្ទាត់ប្រតិបត្តិការ ហើយវេរប្រាក់សងវិញគ្រប់ចំនួនក្នុងរយៈពេល ១ ដល់ ២៤ ម៉ោង (លើកលែងតែករណីអតិថិជនបញ្ចូលឈ្មោះ ឬ ID គណនីខុស ហើយប្រព័ន្ធបានផ្ទេរជោគជ័យរួចរាល់)។',
    // The message to the support that is already written when the customer opens Telegram.
    message: (orderNumber, amount) =>
      `សួស្ដី! ខ្ញុំត្រូវការជំនួយអំពីការបញ្ជាទិញនេះ។\nលេខបញ្ជាទិញ (Order ID)៖ ${orderNumber}\nចំនួនប្រាក់៖ ${amount}`,
  },

  // By `error.code` (API-CONTRACT.md, Section 1). SERVER_ERROR also stands for every code that is not in this list.
  errors: {
    VALIDATION_FAILED: 'ព័ត៌មានខ្លះមិនត្រឹមត្រូវទេ។ សូមពិនិត្យ រួចព្យាយាមម្ដងទៀត។',
    INVALID_PLAYER: 'រកមិនឃើញអ្នកលេងនេះទេ។ សូមពិនិត្យហ្គេម និងលេខ ID ឬឈ្មោះគណនី ម្ដងទៀត។',
    ACCOUNT_BANNED: 'គណនី Roblox នេះត្រូវបានបិទ (Banned) មិនអាចទិញបានទេ។',
    ACCOUNT_NOT_ELIGIBLE: 'គណនី Roblox នេះទទួល Robux មិនបានទេ។ សូមប្រើគណនី ROBLOX ធម្មតា ដែលបានពិនិត្យអាយុរួចហើយ។',
    ACCOUNT_RECEIVE_LIMIT: 'គណនី Roblox នេះទទួល Robux បានដល់កំណត់ហើយ។ សូមព្យាយាមម្ដងទៀតពេលក្រោយ ឬបើក 2-Step Verification។',
    GROUP_NOT_ELIGIBLE:
      'គណនីនេះមិនទាន់នៅក្នុង Group គ្រប់ថ្ងៃកំណត់ទេ។ សូមចុច ប្ដូរអ្នកលេង ដើម្បីមើល Group និងថ្ងៃដែលទិញបាន។',
    GAMEPASS_NOT_FOUND: 'រកមិនឃើញ Gamepass នេះក្នុង Roblox ទេ។ សូមពិនិត្យ link ម្ដងទៀត ហើយដាក់ Gamepass ឱ្យគ្រប់គ្នាមើលឃើញ (Public)។',
    GAMEPASS_NOT_OWNED: 'Gamepass នេះមិនមែនជារបស់គណនីដែលអ្នកបានពិនិត្យទេ។ Gamepass របស់ Group ក៏ប្រើមិនបានដែរ។',
    GAMEPASS_USED: 'Gamepass នេះធ្លាប់ប្រើសម្រាប់ការបញ្ជាទិញមួយរួចហើយ។ សូមបង្កើត Gamepass ថ្មី។',
    GAMEPASS_NOT_FOR_SALE: 'Gamepass នេះមិនទាន់ដាក់លក់ទេ។ សូមបើក On Sale ក្នុង Sales រួចព្យាយាមម្ដងទៀត។',
    GAMEPASS_WRONG_PRICE:
      'តម្លៃ Gamepass មិនត្រូវនឹងតម្លៃដែលបង្ហាញខាងលើទេ។ សូមដាក់តម្លៃឱ្យត្រូវ បិទ Managed Pricing រួចព្យាយាមម្ដងទៀត។',
    LOOKUP_UNAVAILABLE: 'ឥឡូវនេះពិនិត្យឈ្មោះអ្នកលេងមិនបានទេ។ សូមរង់ចាំប៉ុន្មាននាទី រួចព្យាយាមម្ដងទៀត។',
    GAME_NOT_FOUND: 'ឥឡូវនេះមិនទាន់មានលក់សម្រាប់ហ្គេមនេះទេ។',
    PACKAGE_NOT_FOUND: 'កញ្ចប់នេះឈប់លក់ហើយ។ សូមជ្រើសរើសកញ្ចប់ផ្សេង។',
    PAYMENT_UNAVAILABLE:
      'ឥឡូវនេះបង់ប្រាក់មិនបានទេ។ ប្រាក់របស់អ្នកមិនត្រូវបានកាត់ទេ។ សូមរង់ចាំប៉ុន្មាននាទី រួចព្យាយាមម្ដងទៀត។',
    PIN_OUT_OF_STOCK: 'កាតនេះអស់ពីស្តុកហើយ។ សូមជ្រើសរើសកាតផ្សេង ឬព្យាយាមម្ដងទៀតពេលក្រោយ។',
    OUT_OF_STOCK: 'កញ្ចប់នេះអស់ពីស្តុកហើយ។ សូមជ្រើសរើសកញ្ចប់ផ្សេង ឬព្យាយាមម្ដងទៀតពេលក្រោយ។',
    SUPPLIER_CHECK_UNAVAILABLE:
      'ឥឡូវនេះយើងមិនអាចពិនិត្យស្តុករបស់កញ្ចប់នេះបានទេ។ សូមព្យាយាមម្ដងទៀតបន្តិចទៀត។',
    DELIVERY_UNAVAILABLE:
      'ឥឡូវនេះយើងផ្ញើកញ្ចប់នេះមិនបានទេ។ ប្រាក់របស់អ្នកមិនត្រូវបានកាត់ទេ។ សូមព្យាយាមម្ដងទៀតពេលក្រោយ។',
    ORDER_NOT_FOUND: 'រកមិនឃើញការបញ្ជាទិញនេះទេ។',
    ORDER_ALREADY_PAID: 'ការបញ្ជាទិញនេះបានបង់ប្រាក់រួចហើយ។ សូមកុំបង់ប្រាក់ម្ដងទៀត។',
    ORDER_EXPIRED: 'KHQR នេះផុតកំណត់ហើយ។ សូមកុំប្រើវាទៀត។',
    IDEMPOTENCY_KEY_REUSED: 'ព័ត៌មាននៃការបញ្ជាទិញបានប្ដូរ។ សូមព្យាយាមម្ដងទៀត។',
    CSRF_TOKEN_MISMATCH: 'ទំព័រនេះបើកយូរពេកហើយ។ សូមផ្ទុកទំព័រឡើងវិញ រួចព្យាយាមម្ដងទៀត។',
    UNAUTHENTICATED: 'អ៊ីមែល ឬពាក្យសម្ងាត់មិនត្រឹមត្រូវទេ។',
    FORBIDDEN: 'គណនីនេះគ្មានសិទ្ធិចូលផ្នែកគ្រប់គ្រងទេ។',
    ROUTING_OWNER_ONLY: 'គណនីនេះមិនមែនជាម្ចាស់ទេ។ មានតែម្ចាស់ទេដែលអាចជ្រើសរើសអ្នកផ្គត់ផ្គង់បាន។',
    ROUTING_2FA_REQUIRED: 'ត្រូវការការផ្ទៀងផ្ទាត់ 2FA សម្រាប់ម្ចាស់។ សូមចូលឡើងវិញជាមួយលេខកូដ 2FA។',
    ROUTING_DISABLED: 'ការជ្រើសរើសអ្នកផ្គត់ផ្គង់ដោយដៃត្រូវបានបិទ។',
    ROUTING_CONSENT_REQUIRED: 'ត្រូវការកំណត់ចំណាំការយល់ព្រមរបស់អតិថិជន។',
    ROUTING_CANDIDATE_INVALID: 'អ្នកផ្គត់ផ្គង់ដែលបានជ្រើសរើសមិនត្រឹមត្រូវសម្រាប់កញ្ចប់នេះទេ។',
    ROUTING_REVALIDATION_FAILED: 'ការពិនិត្យអ្នកផ្គត់ផ្គង់ឡើងវិញមិនជោគជ័យ។ សូមពិនិត្យជម្រើសផ្សេង ឬព្យាយាមម្ដងទៀត។',
    ROUTING_DECISION_EXISTS: 'មានការសម្រេចចិត្តរួចហើយ។ សូមផ្ទុកទំព័រឡើងវិញ។',
    ORDER_NOT_ROUTABLE: 'ការបញ្ជាទិញនេះលែងអាចជ្រើសរើសអ្នកផ្គត់ផ្គង់បានទេ។',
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
    [/^(\d+) Robux Gift Card$/, 'កាត Roblox $1 Robux'],
    [/^(\d+) ([A-Z]{3}) Gift Card$/, 'កាត Roblox $1 $2'],
    [/^(\d+)-(\d+) seconds$/, '$1-$2 វិនាទី'],
    [/^(\d+)-(\d+) minutes$/, '$1-$2 នាទី'],
    [/^Up to (\d+) days$/, 'យ៉ាងយូរ $1 ថ្ងៃ'],
    [/^(\d+)-(\d+) days$/, '$1-$2 ថ្ងៃ'],
    [/^A few minutes$/, 'ប៉ុន្មាននាទី'],
    [/^First top-up bonus$/, 'បន្ថែមពេជ្រ ពេលបញ្ចូលលើកដំបូង'],
    [/^1x per account$/, 'ទិញបានម្ដងគត់ក្នុងមួយគណនី'],
    [/^Max stack (\d+) weeks$/, 'ទិញបន្តគ្នាបានយ៉ាងច្រើន $1 សប្ដាហ៍'],
    [/^Global \/ Cambodia$/, 'គណនី Global និងកម្ពុជា'],
    [/^Supports KH \/ SG \/ MY \/ PH accounts$/, 'គណនីកម្ពុជា សិង្ហបុរី ម៉ាឡេស៊ី និងហ្វីលីពីន'],
    [
      // A database from before we sold cards in Robux still says "in USD".
      /^Gift card code(?: in USD)?\. You redeem it yourself at roblox\.com\/redeem$/,
      'អ្នកទទួលបានលេខកូដកាត Roblox។ អ្នកបំពេញវាដោយខ្លួនឯងនៅ roblox.com/redeem',
    ],
  ],
};

export default km;
