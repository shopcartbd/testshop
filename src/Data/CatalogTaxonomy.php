<?php
declare(strict_types=1);

namespace AllStore\Data;

/**
 * The store's category catalogue, in the order customers see it.
 *
 * `name` is what the storefront shows. `name_bn` is the owner's own wording and
 * is only ever displayed inside the admin panel, so the shop stays English while
 * the person running it can read the list at a glance.
 *
 * Edit the tree here (or in Admin > Categories) — the seeder reads this array, so
 * a fresh install and a live shop always agree.
 */
final class CatalogTaxonomy
{
    /** @return list<array{name:string,name_bn:string,icon:string,children:list<array{name:string,name_bn:string}>}> */
    public static function groups(): array
    {
        return [
            ['name' => 'Men\'s Winter', 'name_bn' => 'জেন্টস উইন্টার', 'icon' => 'shirt', 'children' => [
                ['name' => 'Solid Hoodie', 'name_bn' => 'সলিড হুডি'],
                ['name' => 'Men\'s Hoodie', 'name_bn' => 'জেন্টস হুডি'],
                ['name' => 'Men\'s Jacket', 'name_bn' => 'জেন্টস জ্যাকেট'],
                ['name' => 'Hoodie & Jacket Set', 'name_bn' => 'হুডি এন্ড জ্যাকেট সেট'],
                ['name' => 'Long Sleeve T-Shirt', 'name_bn' => 'লং স্লীভ টিশার্ট'],
                ['name' => 'Long Sleeve T-Shirt Combo', 'name_bn' => 'লং স্লীভ টিশার্ট কম্বো'],
                ['name' => 'Men\'s Sweater', 'name_bn' => 'জেন্টস সুয়েটার'],
                ['name' => 'Denim & Padded Jacket', 'name_bn' => 'ডেনিম এন্ড প্যাডিং জ্যাকেট'],
                ['name' => 'Shawl', 'name_bn' => 'শাল'],
                ['name' => 'Trousers', 'name_bn' => 'ট্রাউজার'],
                ['name' => 'Pants', 'name_bn' => 'প্যান্ট'],
            ]],
            ['name' => 'Ladies Winter', 'name_bn' => 'লেডিস উইন্টার', 'icon' => 'heart', 'children' => [
                ['name' => 'Ladies Sweatshirt', 'name_bn' => 'লেডিস সুইটসার্ট'],
                ['name' => 'Ladies Sweater & Denim', 'name_bn' => 'লেডিস সোয়েটপা এন্ড ডেনিম'],
                ['name' => 'Ladies Hoodie', 'name_bn' => 'লেডিস হুডি'],
                ['name' => 'Winter Couple Set', 'name_bn' => 'শীতের কাপল সেট'],
                ['name' => 'Overcoat', 'name_bn' => 'ওভারকোট'],
                ['name' => 'Socks', 'name_bn' => 'মোজা'],
                ['name' => 'Ladies Jacket', 'name_bn' => 'লেডিস জ্যাকেট'],
                ['name' => 'Women\'s Pants', 'name_bn' => 'নারীদের প্যান্ট'],
            ]],
            ['name' => 'Kids Winter', 'name_bn' => 'কিডস উইন্টার', 'icon' => 'star', 'children' => [
                ['name' => 'Baby Winter Wear', 'name_bn' => 'বেবি শীতের পোশাক'],
                ['name' => 'Baby Boys Hoodie', 'name_bn' => 'বেবি জেন্টস হুডি'],
                ['name' => 'Baby Girls Hoodie', 'name_bn' => 'বেবি গার্লস হুডি'],
                ['name' => 'Baby Shoes', 'name_bn' => 'বেবি জুতা'],
                ['name' => 'Baby Overcoat', 'name_bn' => 'বেবি ওভারকোট'],
                ['name' => 'Baby Hoodie Set', 'name_bn' => 'বেবি হুডি সেট'],
                ['name' => 'Girls T-Shirt & Pant', 'name_bn' => 'গার্লস টি-শার্ট এন্ড প্যান্ট'],
            ]],
            ['name' => 'Men\'s Products', 'name_bn' => 'ছেলেদের প্রোডাক্ট', 'icon' => 'tag', 'children' => [
                ['name' => 'Stylish Shirt', 'name_bn' => 'স্টাইলিশ শার্ট'],
                ['name' => 'Check Shirt', 'name_bn' => 'চেক শার্ট'],
                ['name' => 'Solid Shirt', 'name_bn' => 'সলিড শার্ট'],
                ['name' => 'Panjabi', 'name_bn' => 'পাঞ্জাবি'],
                ['name' => 'Drop Shoulder T-Shirt', 'name_bn' => 'ড্রপ সোল্ডার টি-শার্ট'],
                ['name' => 'Half Shirt', 'name_bn' => 'হাফ শার্ট'],
                ['name' => 'T-Shirt', 'name_bn' => 'টি শার্ট'],
                ['name' => 'Polo T-Shirt', 'name_bn' => 'পোলো টি-শার্ট'],
                ['name' => 'Half Set Combo', 'name_bn' => 'হাফ সেট কম্বো'],
                ['name' => 'Full Set', 'name_bn' => 'ফুল সেট'],
                ['name' => 'Full Sleeve Set', 'name_bn' => 'ফুল হাতা সেট'],
                ['name' => 'Men\'s Bag', 'name_bn' => 'ছেলেদের ব্যাগ'],
                ['name' => 'Shoes', 'name_bn' => 'জুতা'],
                ['name' => 'Skating Shoe', 'name_bn' => 'স্কেটিং সো'],
            ]],
            ['name' => 'Women\'s Products', 'name_bn' => 'মেয়েদের প্রোডাক্ট', 'icon' => 'sparkles', 'children' => [
                ['name' => 'One Piece', 'name_bn' => 'ওয়ান পিস'],
                ['name' => 'Two Piece', 'name_bn' => 'টু পিস'],
                ['name' => 'Three Piece', 'name_bn' => 'থ্রি পিস'],
                ['name' => 'Cotton Three Piece', 'name_bn' => 'সুতি থ্রি-পিস'],
                ['name' => 'Four Piece', 'name_bn' => 'ফোর পিস'],
                ['name' => 'Saree', 'name_bn' => 'শাড়ি'],
                ['name' => 'Indian Saree', 'name_bn' => 'ইন্ডিয়ান শাড়ি'],
                ['name' => 'Burqa', 'name_bn' => 'বোরকা'],
                ['name' => 'Hijab & Niqab', 'name_bn' => 'হিজাব/নিকাব'],
                ['name' => 'Lehenga & Party Dress', 'name_bn' => 'লেহেঙ্গা & পাটি ড্রেস'],
                ['name' => 'Night Dress', 'name_bn' => 'নাইট ড্রেস'],
                ['name' => 'Jacket Three Piece', 'name_bn' => 'জ্যাকেট থ্রি পিস'],
                ['name' => 'Night & Inner Wear', 'name_bn' => 'নাইট & ইনার'],
                ['name' => 'Couple Dress', 'name_bn' => 'কাপল ড্রেস'],
                ['name' => 'Gown & Kurti', 'name_bn' => 'গাউন & কুর্তি'],
                ['name' => 'Western Dress', 'name_bn' => 'ওয়েস্টার্ন ড্রেস'],
                ['name' => 'Women\'s Bag', 'name_bn' => 'মেয়েদের ব্যাগ'],
                ['name' => 'Ladies T-Shirt', 'name_bn' => 'লেডিস টি-শার্ট'],
            ]],
            ['name' => 'Kids Products', 'name_bn' => 'বাচ্চাদের প্রোডাক্ট', 'icon' => 'gift', 'children' => [
                ['name' => 'Fairy Dress', 'name_bn' => 'পরী ড্রেস'],
                ['name' => 'Baby Burqa', 'name_bn' => 'বেবি বোরকা'],
                ['name' => 'Boys T-Shirt Set', 'name_bn' => 'বয়েজ টি-শার্ট সেট'],
                ['name' => 'Baby Care', 'name_bn' => 'বেবি কেয়ার'],
                ['name' => 'Girls Kameez Set', 'name_bn' => 'গার্লস কাজমিজ সেট'],
                ['name' => 'Baby Toys', 'name_bn' => 'বেবিদের খেলনা'],
                ['name' => 'Kids Panjabi', 'name_bn' => 'বাচ্চা পাঞ্জাবি'],
                ['name' => 'Kids Bag', 'name_bn' => 'ছোট বাচ্চার ব্যাগ'],
                ['name' => 'Girls T-Shirt', 'name_bn' => 'গার্লস টি-শার্ট'],
                ['name' => 'Girls Saree', 'name_bn' => 'গার্লস শাড়ি'],
            ]],
            ['name' => 'Electronics Items', 'name_bn' => 'ইলেকট্রনিক আইটেম', 'icon' => 'cpu', 'children' => [
                ['name' => 'Men\'s Watch', 'name_bn' => 'ছেলেদের ঘড়ি'],
                ['name' => 'Women\'s Watch', 'name_bn' => 'মেয়েদের ঘড়ি'],
                ['name' => 'Watch Combo Pack', 'name_bn' => 'ঘড়ি কম্বো প্যাক'],
                ['name' => 'Waterproof Watch', 'name_bn' => 'ওয়াটার-প্রুফ ঘড়ি'],
                ['name' => 'Couple Watch Combo', 'name_bn' => 'কাপল ঘড়ি কম্বো'],
                ['name' => 'Smart Watch', 'name_bn' => 'স্মার্ট ওয়াচ'],
                ['name' => 'Power Bank', 'name_bn' => 'পাওয়ার ব্যাংক'],
                ['name' => 'Fan', 'name_bn' => 'ফ্যান'],
                ['name' => 'Mobile Accessories', 'name_bn' => 'মোবাইল এক্সেসরিজ'],
                ['name' => 'Speaker', 'name_bn' => 'স্পিকার'],
                ['name' => 'Other Gadgets', 'name_bn' => 'অন্যান্য গেজেট'],
                ['name' => 'Trimmer', 'name_bn' => 'ট্রিমার'],
            ]],
            ['name' => 'Gift Items', 'name_bn' => 'গিফট আইটেম', 'icon' => 'package', 'children' => [
                ['name' => 'Panjabi Combo', 'name_bn' => 'পাঞ্জাবি কম্বো'],
                ['name' => 'Shirt Combo', 'name_bn' => 'শার্ট কম্বো'],
                ['name' => 'Two & Three Piece Combo', 'name_bn' => 'টু ও থ্রি পিস কম্বো'],
                ['name' => 'Saree Gift Combo', 'name_bn' => 'শাড়ি গিফট কম্বো'],
            ]],
            ['name' => 'Jewelry & Cosmetics', 'name_bn' => 'জুয়েলারি এন্ড কসমেটিক', 'icon' => 'award', 'children' => [
                ['name' => 'Jewelry', 'name_bn' => 'জুয়েলারি'],
                ['name' => 'Skin Care', 'name_bn' => 'স্কিন কেয়ার'],
                ['name' => 'Bangles', 'name_bn' => 'চুড়ি'],
                ['name' => 'Other Items (Women)', 'name_bn' => 'অন্যান্য সামগ্রী (মেয়েদের)'],
            ]],
            ['name' => 'Home & Lifestyle', 'name_bn' => 'হোম এন্ড লাইফ স্টাইল', 'icon' => 'home', 'children' => [
                ['name' => 'Umbrella', 'name_bn' => 'ছাতা'],
                ['name' => 'Food Supplement', 'name_bn' => 'ফুড সাপ্লিমেন্ট'],
                ['name' => 'Home Decoration', 'name_bn' => 'গৃহ সজ্জা'],
                ['name' => 'Home Appliances', 'name_bn' => 'গৃহ যন্ত্রাংশ'],
            ]],
        ];
    }
}
