import i18n from "../../../i18n";
import { clockText } from "./attendanceTime";

/**
 * The Attendance page's wording, English and Bangla.
 *
 * Kept here rather than in languages/*.json: en.json is part of the storefront
 * entry chunk every shopper downloads, and none of this is ever shown to one.
 * This module is pulled in only with the admin page (the one exception is the
 * sidebar label, see attendanceMenuLabel.js).
 *
 * The server words nothing: admin API routes set no locale, so a refusal
 * arrives as a status, a reason code and the numbers that go with it, plus an
 * English `message` as a last resort. Every reason of the plan's API Contract
 * is worded here, in both languages, by `reasonText()`.
 */
const text = {
    en: {
        // --- board ---
        title: "Attendance",
        admin_area: "Admin",
        refresh: "Refresh",
        try_again: "Try again",
        load_failed: "Could not reach the server.",
        network_retry: "No answer from the server. Nothing is lost - tap again.",
        something_wrong: "Something went wrong. Try again.",
        offline: "No internet connection.",
        showing_from: "Showing the board from {t}.",
        sign_in: "Shift in",
        present: "Present",
        absent: "Absent",
        leave: "Leave",
        waiting: "Not signed in",
        sign_in_by: "on time until {t}",
        off_day_row: "Off day",
        closed_day_row: "Shop closed",
        signed_in_at: "Present {t}",
        locked_row: "Locked, {n} min left",
        locked_row_one: "Locked, 1 min left",
        wrong_pin_count: "{n} wrong PINs",
        opens_line: "Sign-in opens {t}",
        closes_line: "Sign-in closes {t}",
        closed_line: "Shift-in closed {t}",
        late_line: "Late since {t} · fine Tk {f} a minute · closes {c}",
        late_now: "late, Tk {f} a minute, until {c}",
        late_fine: "Late {n} min, fine {f}",
        taka: "Tk {n}",
        off_day_line: "{d}, off day",
        closed_day_line: "Closed: {note}",
        closed_day_plain: "The shop is closed today",
        by_admin_note: "Set by the admin",
        no_tracked: "Nobody is on the attendance list yet. Open Admin and add each employee in the Employees tab.",
        signed_in_ok: "{name} is present at {t}.",
        already_ok: "{name} already signed in at {t}.",
        already_plain: "{name} is already marked present.",
        device_name_here: "This device: {name}",

        // --- PIN pad ---
        pin_pad_title: "{name}, type your PIN",
        pin_digits: "4 to 8 digits",
        pin_entered: "{n} digits typed",
        tries_left: "{n} tries left",
        tries_left_one: "1 try left",
        key_digit: "Number {n}",
        key_backspace: "Delete the last digit",
        key_clear: "Clear",
        cancel: "Cancel",
        working: "Please wait…",

        // --- admin gate ---
        admin_title: "Attendance admin",
        admin_pin: "Admin PIN",
        admin_pin_help: "The PIN is kept on this page only. It is forgotten when you leave and after 5 quiet minutes.",
        open_admin: "Open",
        close_admin: "Close",
        default_pin_warning: "Attendance still uses the starting PIN. Change it in Settings so only you can correct a day.",
        wrong_tries_notice: "{n} wrong PIN tries since this was last opened.",
        wrong_tries_notice_one: "1 wrong PIN try since this was last opened.",
        wrong_tries_last: "Last at {t}.",
        tab_month: "Month",
        tab_pins: "Employees",
        tab_settings: "Settings",
        tab_history: "History",

        // --- month tab ---
        employee: "Employee",
        all_branches: "All branches",
        branch: "Branch",
        previous_month: "Previous month",
        next_month: "Next month",
        this_month: "This month",
        export_excel: "Excel",
        exporting: "Preparing the file…",
        total_present: "P",
        total_absent: "A",
        total_leave: "L",
        total_late: "Late",
        total_fine: "Fine",
        legend: "P present · A absent · L leave · - off day · H closed · . today, not decided yet",
        legend_admin: "A box with a ring was set by the admin.",
        no_rows: "Nobody is tracked in this month.",
        clear_mark: "Clear",
        note: "Note",
        note_placeholder: "Why? (the staff never see this)",
        save: "Save",
        saving: "Saving…",
        saved: "Saved.",
        set_by_pin: "Shifted in at {t}",
        set_by_admin: "Set by {by}",
        set_by_admin_on: "Set by {by} on {d} at {t}",
        set_by_auto: "Not signed in by the last time",
        nothing_recorded: "Nothing recorded for this day.",
        future_day_note: "A day still to come takes only Leave, for planned leave.",
        not_active: "no longer active",
        day_of_month: "Day {n}",

        // --- PINs tab ---
        set_pin: "Set PIN",
        change_pin: "Change PIN / time",
        remove_pin: "Remove PIN",
        unlock: "Unlock",
        new_pin: "New PIN (4-8 digits)",
        confirm_pin: "Type it again",
        pins_differ: "The two PINs are not the same.",
        has_pin: "PIN set",
        no_pin: "No PIN",
        tracked_from: "Tracked from {d}",
        remove_pin_confirm: "Remove this PIN? The employee stops being tracked from now on; the days already recorded stay.",
        pin_saved: "PIN saved.",
        pin_removed: "PIN removed.",
        unlocked: "Unlocked.",
        locked_badge: "Locked {n} min",
        own_time_label: "On time until",
        own_time_shop: "Same as the shop ({t})",
        own_time_own: "A time of their own",
        own_time_help: "After this time a shift-in is late and fined per minute.",
        on_list: "On attendance",
        not_on_list: "Not on attendance",
        add_to_list: "Add to attendance",
        change_time: "Change time",
        remove_from_list: "Remove from attendance",
        remove_from_list_confirm: "Remove this employee from attendance? They stop being tracked from now on; the days already recorded stay.",
        added_to_list: "Added to attendance.",
        removed_from_list: "Removed from attendance.",
        own_time_row: "last time {t}",
        pin_keep_help: "Leave the two PIN boxes empty to keep the PIN and change only the time.",
        time_saved: "Last time saved.",
        no_employees: "No employee for this login to manage.",

        // --- settings tab ---
        off_days_label: "Weekly off day",
        off_days_help: "Tick every day the shop keeps no attendance.",
        opens_at_label: "Sign-in opens",
        last_time_label: "On time until",
        last_time_help: "After this a shift-in is late and fined. For everyone without a time of their own (set in the Employees tab).",
        closes_at_label: "Shift-in closes",
        closes_at_help: "Late (fined) between the on-time limit and this. After it: no shift-in, Absent.",
        fine_per_minute_label: "Late fine per minute (Tk)",
        fine_per_minute_help: "0 = no fine. A changed rate applies from the next shift-in; past fines stay.",
        max_tries_label: "Wrong admin PINs allowed",
        lock_minutes_label: "Locked for (minutes)",
        devices_only_label: "Sign-in only on approved devices",
        devices_only_help: "Off: anyone signed in to the website can give attendance from any phone. On: only the devices below.",
        telegram_sign_in_label: "Telegram message when an employee shifts in",
        telegram_sign_in_help: "Sent to the shop's Telegram chat (Settings → Telegram) with the time, the branch and the login used.",
        save_settings: "Save settings",
        settings_saved: "Settings saved.",
        hour: "Hour",
        minute: "Minute",
        am: "AM",
        pm: "PM",
        devices_title: "Approved devices",
        device_name: "Name for this device",
        device_name_placeholder: "Shop till, Owner's phone…",
        approve_device: "Approve this device",
        approved_by: "Approved by {by}",
        last_used: "Last used {t}",
        never_used: "Not used yet",
        this_device: "this device",
        remove: "Remove",
        remove_device_confirm: "Remove this device? Nobody will be able to sign in on it until it is approved again.",
        no_devices: "No device approved yet.",
        special_days_title: "Special days",
        special_days_help: "A date the shop is closed, or a working day on the weekly off day.",
        date: "Date",
        kind: "Kind",
        kind_closed: "Closed",
        kind_working: "Working",
        kind_normal: "Normal (follow the weekly rule)",
        save_day: "Save day",
        no_special_days: "No special day set.",
        warn_working_past: "{d} has already passed. Making it a working day gives every tracked employee an Absent for it. Save anyway?",
        yes_save: "Yes, save",
        change_admin_pin: "Change the admin PIN",
        current_pin: "Current PIN",
        admin_pin_changed: "The admin PIN is changed. Type the new one to carry on.",
        forgot_pin_help: "If the PIN is forgotten, it can be put back to the starting PIN from the server.",

        // --- history tab ---
        history_title: "History",
        all_employees: "All employees",
        wrong_only: "Wrong PIN tries only",
        when: "When",
        who: "Account",
        what: "What happened",
        device: "Device",
        details: "Details",
        load_more: "Show more",
        no_events: "Nothing recorded yet.",
        system: "the website",
        shop_time: "the shop's time",
        switch_on: "on",
        switch_off: "off",

        // --- event actions ---
        action_sign_in: "Shifted in",
        action_added: "Added to attendance",
        action_removed: "Removed from attendance",
        action_wrong_pin: "Wrong PIN",
        action_locked: "PIN locked",
        action_unlock: "Unlocked",
        action_mark: "Day changed",
        action_clear: "Day cleared",
        action_pin_set: "PIN set",
        action_pin_removed: "PIN removed",
        action_time_set: "Last time changed",
        action_settings_changed: "Settings changed",
        action_special_day: "Special day changed",
        action_device_approved: "Device approved",
        action_device_removed: "Device removed",
        action_admin_opened: "Admin area opened",
        action_admin_wrong_pin: "Wrong admin PIN",
        action_admin_locked: "Admin PIN locked",
        action_admin_pin_changed: "Admin PIN changed",
        action_admin_pin_reset: "Admin PIN put back to the default",

        // --- weekdays (ISO: Monday = 1) ---
        weekday_1: "Monday",
        weekday_2: "Tuesday",
        weekday_3: "Wednesday",
        weekday_4: "Thursday",
        weekday_5: "Friday",
        weekday_6: "Saturday",
        weekday_7: "Sunday",

        // --- refusals, one per reason code of the API contract ---
        reason_wrong_pin: "Wrong PIN. {n} tries left.",
        reason_wrong_pin_one: "Wrong PIN. 1 try left.",
        reason_locked: "Too many wrong PINs. Try again in {n} minutes.",
        reason_locked_one: "Too many wrong PINs. Try again in 1 minute.",
        reason_not_open_yet: "Sign-in opens at {t}.",
        reason_closed_for_today: "Shift-in closed at {t}. Ask the admin to put the day right.",
        reason_closes_before_last_time: "Shift-in cannot close before the on-time limit.",
        reason_off_day: "{d} is the weekly off day, so there is no attendance.",
        reason_closed_day: "The shop is closed today: {note}.",
        reason_closed_day_plain: "The shop is closed today, so there is no attendance.",
        reason_marked_by_admin: "The admin has already marked this day {state}.",
        reason_device_not_approved: "This device is not approved for attendance. An admin can approve it with the PIN.",
        reason_employee_not_found: "That employee is not on this login's list.",
        reason_device_not_found: "That device is already gone.",
        reason_admin_pin_required: "Type the admin PIN.",
        reason_admin_wrong_pin: "Wrong admin PIN. {n} tries left.",
        reason_admin_wrong_pin_one: "Wrong admin PIN. 1 try left.",
        reason_admin_locked: "Too many wrong admin PINs. Try again in {n} minutes.",
        reason_admin_locked_one: "Too many wrong admin PINs. Try again in 1 minute.",
        reason_pin_format: "A PIN must be {min} to {max} digits, numbers only.",
        reason_pin_matches_admin: "That is the admin PIN. Choose a different one.",
        reason_pin_matches_employee: "An employee already uses that PIN. Choose a different one.",
        reason_future_mark: "A day still to come can only be set to Leave, or cleared.",
        reason_invalid_window: "The opening time must not be after the last time.",
        reason_time_before_opening: "The last time must be after the opening time ({t}).",
        reason_pin_needed_first: "Give this employee a PIN first.",
        reason_add_first: "Add this employee to attendance first.",
        reason_opens_after_employee_time: "{name} has a last time of {t}. The opening time must be before it.",
        error_validation: "Please check what you typed and try again.",
        error_throttle: "Too many requests just now. Wait a minute and try again.",
        error_server: "The server could not do that. Try again.",
    },
    bn: {
        // --- board ---
        title: "হাজিরা",
        admin_area: "অ্যাডমিন",
        refresh: "নতুন করে দেখুন",
        try_again: "আবার চেষ্টা করুন",
        load_failed: "সার্ভারে পৌঁছানো যায়নি।",
        network_retry: "সার্ভার থেকে উত্তর আসেনি। কিছু হারায়নি - আবার চাপুন।",
        something_wrong: "কিছু একটা সমস্যা হয়েছে। আবার চেষ্টা করুন।",
        offline: "ইন্টারনেট সংযোগ নেই।",
        showing_from: "{t}-এর হাজিরা দেখানো হচ্ছে।",
        sign_in: "শিফট ইন",
        present: "উপস্থিত",
        absent: "অনুপস্থিত",
        leave: "ছুটি",
        waiting: "সাইন ইন করা হয়নি",
        sign_in_by: "{t} পর্যন্ত সময়মতো",
        off_day_row: "সাপ্তাহিক ছুটি",
        closed_day_row: "দোকান বন্ধ",
        signed_in_at: "উপস্থিত {t}",
        locked_row: "লক, আরও {n} মিনিট",
        locked_row_one: "লক, আরও ১ মিনিট",
        wrong_pin_count: "{n} বার ভুল পিন",
        opens_line: "সাইন ইন শুরু {t}",
        closes_line: "সাইন ইন শেষ {t}",
        closed_line: "শিফট ইন বন্ধ হয়েছে {t}",
        late_line: "{t}-এর পর দেরি · প্রতি মিনিটে {f} টাকা জরিমানা · বন্ধ {c}",
        late_now: "দেরি, প্রতি মিনিটে {f} টাকা, {c} পর্যন্ত",
        late_fine: "{n} মিনিট দেরি, জরিমানা {f}",
        taka: "{n} টাকা",
        off_day_line: "{d}, সাপ্তাহিক ছুটি",
        closed_day_line: "বন্ধ: {note}",
        closed_day_plain: "আজ দোকান বন্ধ",
        by_admin_note: "অ্যাডমিন বসিয়েছেন",
        no_tracked: "হাজিরার তালিকায় এখনো কেউ নেই। অ্যাডমিন খুলে কর্মী ট্যাবে প্রত্যেককে যোগ করুন।",
        signed_in_ok: "{name} {t}-এ উপস্থিত।",
        already_ok: "{name} আগেই {t}-এ সাইন ইন করেছেন।",
        already_plain: "{name} আগে থেকেই উপস্থিত আছেন।",
        device_name_here: "এই ডিভাইস: {name}",

        // --- PIN pad ---
        pin_pad_title: "{name}, আপনার পিন দিন",
        pin_digits: "৪ থেকে ৮ সংখ্যা",
        pin_entered: "{n} সংখ্যা দেওয়া হয়েছে",
        tries_left: "আরও {n} বার চেষ্টা করা যাবে",
        tries_left_one: "আরও ১ বার চেষ্টা করা যাবে",
        key_digit: "সংখ্যা {n}",
        key_backspace: "শেষ সংখ্যা মুছুন",
        key_clear: "মুছে ফেলুন",
        cancel: "বাতিল",
        working: "একটু অপেক্ষা করুন…",

        // --- admin gate ---
        admin_title: "হাজিরা অ্যাডমিন",
        admin_pin: "অ্যাডমিন পিন",
        admin_pin_help: "পিন শুধু এই পেজেই থাকে। পেজ ছাড়লে এবং ৫ মিনিট কিছু না করলে মুছে যায়।",
        open_admin: "খুলুন",
        close_admin: "বন্ধ করুন",
        default_pin_warning: "হাজিরায় এখনো শুরুর পিন চলছে। সেটিংসে গিয়ে বদলে নিন, যাতে শুধু আপনিই দিন ঠিক করতে পারেন।",
        wrong_tries_notice: "গতবার খোলার পর {n} বার ভুল পিন দেওয়া হয়েছে।",
        wrong_tries_notice_one: "গতবার খোলার পর ১ বার ভুল পিন দেওয়া হয়েছে।",
        wrong_tries_last: "শেষবার {t}।",
        tab_month: "মাস",
        tab_pins: "কর্মী",
        tab_settings: "সেটিংস",
        tab_history: "ইতিহাস",

        // --- month tab ---
        employee: "কর্মী",
        all_branches: "সব শাখা",
        branch: "শাখা",
        previous_month: "আগের মাস",
        next_month: "পরের মাস",
        this_month: "এই মাস",
        export_excel: "এক্সেল",
        exporting: "ফাইল তৈরি হচ্ছে…",
        total_present: "উ",
        total_absent: "অ",
        total_leave: "ছ",
        total_late: "দেরি",
        total_fine: "জরিমানা",
        legend: "P উপস্থিত · A অনুপস্থিত · L ছুটি · - সাপ্তাহিক ছুটি · H বন্ধ · . আজ, এখনো ঠিক হয়নি",
        legend_admin: "গোল দাগ দেওয়া ঘর অ্যাডমিন বসিয়েছেন।",
        no_rows: "এই মাসে কারও হাজিরা রাখা হয়নি।",
        clear_mark: "মুছে ফেলুন",
        note: "মন্তব্য",
        note_placeholder: "কারণ? (কর্মীরা এটা দেখেন না)",
        save: "সেভ করুন",
        saving: "সেভ হচ্ছে…",
        saved: "সেভ হয়েছে।",
        set_by_pin: "{t}-এ শিফট ইন",
        set_by_admin: "{by} বসিয়েছেন",
        set_by_admin_on: "{by} বসিয়েছেন, {d} তারিখে {t}-এ",
        set_by_auto: "শেষ সময়ের মধ্যে সাইন ইন হয়নি",
        nothing_recorded: "এই দিনের কিছু লেখা নেই।",
        future_day_note: "সামনের দিনে শুধু ছুটি বসানো যায়, আগে থেকে ঠিক করা ছুটির জন্য।",
        not_active: "আর কাজ করেন না",
        day_of_month: "{n} তারিখ",

        // --- PINs tab ---
        set_pin: "পিন দিন",
        change_pin: "পিন / সময় বদলান",
        remove_pin: "পিন সরান",
        unlock: "লক খুলুন",
        new_pin: "নতুন পিন (৪-৮ সংখ্যা)",
        confirm_pin: "আবার লিখুন",
        pins_differ: "দুটি পিন এক নয়।",
        has_pin: "পিন দেওয়া আছে",
        no_pin: "পিন নেই",
        tracked_from: "{d} থেকে হাজিরা",
        remove_pin_confirm: "পিন সরাবেন? এরপর থেকে এই কর্মীর হাজিরা রাখা হবে না; আগের দিনগুলো থেকে যাবে।",
        pin_saved: "পিন সেভ হয়েছে।",
        pin_removed: "পিন সরানো হয়েছে।",
        unlocked: "লক খোলা হয়েছে।",
        locked_badge: "লক {n} মিনিট",
        own_time_label: "সময়মতো আসার শেষ সময়",
        own_time_shop: "দোকানের সময় ({t})",
        own_time_own: "নিজের আলাদা সময়",
        own_time_help: "এই সময়ের পর শিফট ইন করলে দেরি ধরা হবে এবং প্রতি মিনিটে জরিমানা হবে।",
        on_list: "হাজিরায় আছেন",
        not_on_list: "হাজিরায় নেই",
        add_to_list: "হাজিরায় যোগ করুন",
        change_time: "সময় বদলান",
        remove_from_list: "হাজিরা থেকে সরান",
        remove_from_list_confirm: "এই কর্মীকে হাজিরা থেকে সরাবেন? এখন থেকে আর হিসাব হবে না; আগের দিনগুলো থেকে যাবে।",
        added_to_list: "হাজিরায় যোগ করা হয়েছে।",
        removed_from_list: "হাজিরা থেকে সরানো হয়েছে।",
        own_time_row: "শেষ সময় {t}",
        pin_keep_help: "শুধু সময় বদলাতে চাইলে পিনের দুটি ঘর ফাঁকা রাখুন, পিন আগেরটাই থাকবে।",
        time_saved: "শেষ সময় সেভ হয়েছে।",
        no_employees: "এই লগইনের জন্য কোনো কর্মী নেই।",

        // --- settings tab ---
        off_days_label: "সাপ্তাহিক ছুটির দিন",
        off_days_help: "যেসব দিনে দোকান হাজিরা রাখে না, সেগুলো টিক দিন।",
        opens_at_label: "সাইন ইন শুরুর সময়",
        last_time_label: "সময়মতো আসার শেষ সময়",
        last_time_help: "এর পর শিফট ইন করলে দেরি ও জরিমানা। যাদের নিজের আলাদা সময় নেই তাদের সবার জন্য (আলাদা সময় কর্মী ট্যাবে)।",
        closes_at_label: "শিফট ইন বন্ধ",
        closes_at_help: "শেষ সময় থেকে এই সময় পর্যন্ত দেরি (জরিমানা)। এর পর শিফট ইন নেই, অনুপস্থিত।",
        fine_per_minute_label: "দেরির জরিমানা, প্রতি মিনিট (টাকা)",
        fine_per_minute_help: "০ = জরিমানা নেই। নতুন হার পরের শিফট ইন থেকে চলবে; আগের জরিমানা থেকে যাবে।",
        max_tries_label: "কতবার ভুল পিন দেওয়া যাবে",
        lock_minutes_label: "কত মিনিট লক থাকবে",
        devices_only_label: "শুধু অনুমোদিত ডিভাইসে সাইন ইন",
        devices_only_help: "বন্ধ: ওয়েবসাইটে লগইন থাকলে যেকোনো ফোন থেকে হাজিরা দেওয়া যাবে। চালু: শুধু নিচের ডিভাইসগুলো থেকে।",
        telegram_sign_in_label: "কর্মী শিফট ইন করলে টেলিগ্রামে মেসেজ",
        telegram_sign_in_help: "দোকানের টেলিগ্রাম চ্যাটে (সেটিংস → টেলিগ্রাম) সময়, শাখা আর কোন লগইন থেকে দেওয়া হয়েছে তা সহ যাবে।",
        save_settings: "সেটিংস সেভ করুন",
        settings_saved: "সেটিংস সেভ হয়েছে।",
        hour: "ঘণ্টা",
        minute: "মিনিট",
        am: "AM",
        pm: "PM",
        devices_title: "অনুমোদিত ডিভাইস",
        device_name: "এই ডিভাইসের নাম",
        device_name_placeholder: "দোকানের কম্পিউটার, মালিকের ফোন…",
        approve_device: "এই ডিভাইস অনুমোদন করুন",
        approved_by: "{by} অনুমোদন করেছেন",
        last_used: "শেষ ব্যবহার {t}",
        never_used: "এখনো ব্যবহার হয়নি",
        this_device: "এই ডিভাইস",
        remove: "সরান",
        remove_device_confirm: "এই ডিভাইস সরাবেন? আবার অনুমোদন না করা পর্যন্ত এখান থেকে কেউ সাইন ইন করতে পারবে না।",
        no_devices: "এখনো কোনো ডিভাইস অনুমোদন করা হয়নি।",
        special_days_title: "বিশেষ দিন",
        special_days_help: "দোকান বন্ধ থাকার তারিখ, বা সাপ্তাহিক ছুটির দিনে কাজের দিন।",
        date: "তারিখ",
        kind: "ধরন",
        kind_closed: "বন্ধ",
        kind_working: "কাজের দিন",
        kind_normal: "স্বাভাবিক (সাপ্তাহিক নিয়ম মানবে)",
        save_day: "দিন সেভ করুন",
        no_special_days: "কোনো বিশেষ দিন নেই।",
        warn_working_past: "{d} তারিখ আগেই চলে গেছে। কাজের দিন করলে হাজিরার সব কর্মীর ওই দিনে অনুপস্থিতি বসে যাবে। তবুও সেভ করবেন?",
        yes_save: "হ্যাঁ, সেভ করুন",
        change_admin_pin: "অ্যাডমিন পিন বদলান",
        current_pin: "এখনকার পিন",
        admin_pin_changed: "অ্যাডমিন পিন বদলে গেছে। চালিয়ে যেতে নতুন পিন দিন।",
        forgot_pin_help: "পিন ভুলে গেলে সার্ভার থেকে আবার শুরুর পিনে ফেরানো যায়।",

        // --- history tab ---
        history_title: "ইতিহাস",
        all_employees: "সব কর্মী",
        wrong_only: "শুধু ভুল পিন",
        when: "কখন",
        who: "অ্যাকাউন্ট",
        what: "কী হয়েছে",
        device: "ডিভাইস",
        details: "বিস্তারিত",
        load_more: "আরও দেখুন",
        no_events: "এখনো কিছু লেখা হয়নি।",
        system: "ওয়েবসাইট",
        shop_time: "দোকানের সময়",
        switch_on: "চালু",
        switch_off: "বন্ধ",

        // --- event actions ---
        action_sign_in: "শিফট ইন",
        action_added: "হাজিরায় যোগ",
        action_removed: "হাজিরা থেকে সরানো",
        action_wrong_pin: "ভুল পিন",
        action_locked: "পিন লক হয়েছে",
        action_unlock: "লক খোলা হয়েছে",
        action_mark: "দিন বদলানো হয়েছে",
        action_clear: "দিন মুছে ফেলা হয়েছে",
        action_pin_set: "পিন দেওয়া হয়েছে",
        action_pin_removed: "পিন সরানো হয়েছে",
        action_time_set: "শেষ সময় বদলানো হয়েছে",
        action_settings_changed: "সেটিংস বদলানো হয়েছে",
        action_special_day: "বিশেষ দিন বদলানো হয়েছে",
        action_device_approved: "ডিভাইস অনুমোদন",
        action_device_removed: "ডিভাইস সরানো হয়েছে",
        action_admin_opened: "অ্যাডমিন খোলা হয়েছে",
        action_admin_wrong_pin: "ভুল অ্যাডমিন পিন",
        action_admin_locked: "অ্যাডমিন পিন লক হয়েছে",
        action_admin_pin_changed: "অ্যাডমিন পিন বদলানো হয়েছে",
        action_admin_pin_reset: "অ্যাডমিন পিন আবার শুরুর পিনে ফেরানো হয়েছে",

        // --- weekdays (ISO: Monday = 1) ---
        weekday_1: "সোমবার",
        weekday_2: "মঙ্গলবার",
        weekday_3: "বুধবার",
        weekday_4: "বৃহস্পতিবার",
        weekday_5: "শুক্রবার",
        weekday_6: "শনিবার",
        weekday_7: "রবিবার",

        // --- refusals, one per reason code of the API contract ---
        reason_wrong_pin: "পিন ভুল। আরও {n} বার চেষ্টা করা যাবে।",
        reason_wrong_pin_one: "পিন ভুল। আরও ১ বার চেষ্টা করা যাবে।",
        reason_locked: "অনেকবার ভুল পিন দেওয়া হয়েছে। {n} মিনিট পরে আবার চেষ্টা করুন।",
        reason_locked_one: "অনেকবার ভুল পিন দেওয়া হয়েছে। ১ মিনিট পরে আবার চেষ্টা করুন।",
        reason_not_open_yet: "সাইন ইন শুরু হবে {t}-এ।",
        reason_closed_for_today: "শিফট ইন {t}-এ বন্ধ হয়ে গেছে। দিনটি ঠিক করার জন্য অ্যাডমিনকে বলুন।",
        reason_closes_before_last_time: "সময়মতো আসার শেষ সময়ের আগে শিফট ইন বন্ধ করা যাবে না।",
        reason_off_day: "{d} সাপ্তাহিক ছুটি, তাই হাজিরা নেই।",
        reason_closed_day: "আজ দোকান বন্ধ: {note}।",
        reason_closed_day_plain: "আজ দোকান বন্ধ, তাই হাজিরা নেই।",
        reason_marked_by_admin: "অ্যাডমিন আজকের দিনটি {state} বসিয়ে দিয়েছেন।",
        reason_device_not_approved: "এই ডিভাইস হাজিরার জন্য অনুমোদিত নয়। অ্যাডমিন পিন দিয়ে অনুমোদন করতে পারেন।",
        reason_employee_not_found: "এই কর্মী এই লগইনের তালিকায় নেই।",
        reason_device_not_found: "ডিভাইসটি আগেই সরানো হয়েছে।",
        reason_admin_pin_required: "অ্যাডমিন পিন দিন।",
        reason_admin_wrong_pin: "অ্যাডমিন পিন ভুল। আরও {n} বার চেষ্টা করা যাবে।",
        reason_admin_wrong_pin_one: "অ্যাডমিন পিন ভুল। আরও ১ বার চেষ্টা করা যাবে।",
        reason_admin_locked: "অনেকবার ভুল অ্যাডমিন পিন দেওয়া হয়েছে। {n} মিনিট পরে আবার চেষ্টা করুন।",
        reason_admin_locked_one: "অনেকবার ভুল অ্যাডমিন পিন দেওয়া হয়েছে। ১ মিনিট পরে আবার চেষ্টা করুন।",
        reason_pin_format: "পিন {min} থেকে {max} সংখ্যার হতে হবে, শুধু সংখ্যা।",
        reason_pin_matches_admin: "এটি অ্যাডমিন পিন। অন্য একটি দিন।",
        reason_pin_matches_employee: "এই পিন আরেকজন কর্মী ব্যবহার করছেন। অন্য একটি দিন।",
        reason_future_mark: "সামনের দিনে শুধু ছুটি বসানো যায়, বা মুছে ফেলা যায়।",
        reason_invalid_window: "শুরুর সময় শেষ সময়ের পরে হতে পারে না।",
        reason_time_before_opening: "শেষ সময় সাইন ইন শুরুর সময়ের ({t}) পরে হতে হবে।",
        reason_pin_needed_first: "আগে এই কর্মীকে পিন দিন।",
        reason_add_first: "আগে এই কর্মীকে হাজিরায় যোগ করুন।",
        reason_opens_after_employee_time: "{name}-এর শেষ সময় {t}। সাইন ইন শুরুর সময় এর আগে হতে হবে।",
        error_validation: "যা লিখেছেন একবার দেখে আবার চেষ্টা করুন।",
        error_throttle: "একসাথে অনেক অনুরোধ গেছে। এক মিনিট পরে আবার চেষ্টা করুন।",
        error_server: "সার্ভার কাজটি করতে পারেনি। আবার চেষ্টা করুন।",
    },
};

export { text };

/** The page's wording, in the language the admin panel is showing. */
export function tr(key, params = {}) {
    const locale = i18n.global.locale.value;
    let value = (text[locale] && text[locale][key]) || text.en[key] || key;

    Object.keys(params).forEach((name) => {
        value = value.split("{" + name + "}").join(params[name]);
    });

    return value;
}

/** AM/PM as this language writes them, for attendanceTime's clockText. */
export function meridiem() {
    return { am: tr("am"), pm: tr("pm") };
}

/** A 24-hour server time shown 12-hour, in this language. */
export function at(value) {
    return clockText(value, meridiem());
}

/** "Monday" from the server's ISO weekday number. */
export function weekday(number) {
    return tr("weekday_" + number);
}

/** "Present" / "Absent" / "Leave" / "Not signed in" from the board's state. */
export function stateName(state) {
    return tr(state === "waiting" ? "waiting" : state);
}

/** One of the plural pair, so nothing ever reads "1 tries left". */
function plural(key, count) {
    return Number(count) === 1 ? tr(key + "_one", { n: count }) : tr(key, { n: count });
}

/**
 * A refusal in words.
 *
 * `result` is what attendanceHttp hands back: `{status, reason, data, message}`.
 * A reason the contract names is worded here, with the numbers the server
 * sent. A 422 or a 429 with no reason at all is Laravel validation or a
 * throttle, which need a line of their own. Anything else falls back to the
 * server's English `message`, so a reason added later is at least readable.
 */
export function reasonText(result) {
    const reason = (result && result.reason) || null;
    const data = (result && result.data) || {};
    const status = result ? result.status : 0;

    switch (reason) {
        case "wrong_pin":
            return plural("reason_wrong_pin", data.tries_left);
        case "admin_wrong_pin":
            return plural("reason_admin_wrong_pin", data.tries_left);
        case "locked":
            return plural("reason_locked", data.minutes_left);
        case "admin_locked":
            return plural("reason_admin_locked", data.minutes_left);
        case "not_open_yet":
            return tr("reason_not_open_yet", { t: at(data.opens_at) });
        case "closed_for_today":
            return tr("reason_closed_for_today", { t: at(data.last_time) });
        case "off_day":
            return tr("reason_off_day", { d: weekday(data.weekday) });
        case "closed_day":
            return data.note ? tr("reason_closed_day", { note: data.note }) : tr("reason_closed_day_plain");
        case "marked_by_admin":
            return tr("reason_marked_by_admin", { state: stateName(data.state) });
        case "pin_format":
            return tr("reason_pin_format", { min: data.min ?? 4, max: data.max ?? 8 });
        case "time_before_opening":
            return tr("reason_time_before_opening", { t: at(data.opens_at) });
        case "opens_after_employee_time":
            return tr("reason_opens_after_employee_time", { name: data.employee || "", t: at(data.last_time) });
        case "pin_needed_first":
        case "add_first":
        case "closes_before_last_time":
        case "device_not_approved":
        case "employee_not_found":
        case "device_not_found":
        case "admin_pin_required":
        case "pin_matches_admin":
        case "pin_matches_employee":
        case "future_mark":
        case "invalid_window":
            return tr("reason_" + reason);
        default:
            break;
    }

    // No reason: Laravel validation, a throttle, or no answer at all.
    if (!reason) {
        if (status === 429) {
            return tr("error_throttle");
        }
        if (status === 422) {
            return tr("error_validation");
        }
        if (!status) {
            return tr("network_retry");
        }

        return (result && result.message) || tr("error_server");
    }

    // A reason this page does not know yet: the server's English fallback.
    return (result && result.message) || tr("error_server");
}

/** The first field error of a validation answer, for a form that has one. */
export function firstError(result) {
    const errors = (result && result.errors) || null;
    if (!errors) {
        return "";
    }

    const field = Object.keys(errors)[0];

    return field ? [].concat(errors[field])[0] : "";
}
